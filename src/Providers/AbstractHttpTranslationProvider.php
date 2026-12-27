<?php
/*
 * Created on   : Sat Aug 15 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : AbstractHttpTranslationProvider.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace TranslationToolkit\Providers;

use APIToolkit\Contracts\Abstracts\API\ClientAbstract;
use APIToolkit\Exceptions\ApiException;
use Closure;
use CommonToolkit\Helper\Data\JsonHelper;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Throwable;
use TranslationToolkit\Contracts\Interfaces\TranslationProviderInterface;
use TranslationToolkit\Entities\TranslationResult;
use TranslationToolkit\Exceptions\{TranslationException, UnsupportedLanguageException};

/**
 * HTTP-Fundament der Übersetzungs-Provider: Requests laufen über den
 * Retry-Pfad des api-toolkit (Backoff, Rate-Limit-Handling, Log-Redaktion);
 * dessen typisierte Exceptions werden in die {@see TranslationException}
 * des Ports übersetzt.
 */
abstract class AbstractHttpTranslationProvider extends ClientAbstract implements TranslationProviderInterface {
    /**
     * Quelltexte (`text`, `Text`, `q`) und Glossareinträge (`entries`) sind Inhalte der Nutzer.
     * Das api-toolkit protokolliert sonst jede Anfrage auf Debug-Stufe im Klartext.
     */
    protected const SENSITIVE_PARAMS = [...parent::SENSITIVE_PARAMS, 'text', 'q', 'entries'];

    /** Steht im Log anstelle der Fehlerantwort. */
    private const ANSWER_WITHHELD = '[nicht protokolliert, kann Text der Nutzer enthalten]';

    /** Anzeigename für Fehlermeldungen (z.B. "DeepL"). */
    abstract protected function providerLabel(): string;

    /**
     * @param array<string, mixed> $options
     */
    protected function send(string $method, string $path, array $options = []): ResponseInterface {
        // Das api-toolkit wiederholt nicht-idempotente Methoden seit 1.6 nicht
        // mehr, sobald der Request den Server erreicht haben koennte -- gegen
        // Doppel-Wirkungen wie doppelt angelegte Datensaetze. Uebersetzen ist
        // seiteneffektfrei: dieselbe Anfrage liefert dieselbe Antwort und legt
        // serverseitig nichts an, ein fehlgeschlagener Versuch hinterlaesst
        // also nichts, was ein zweiter verdoppeln koennte. Ohne dieses Opt-in
        // reicht ein einzelnes 503 oder 429 bis zum Aufrufer durch.
        $options['retry_non_idempotent'] ??= true;

        try {
            return $this->requestWithRetry($method, $path, $options);
        } catch (ApiException $e) {
            throw $this->translateApiException($e);
        } catch (Throwable $e) {
            throw new TranslationException(sprintf('%s-Anfrage fehlgeschlagen: %s', $this->providerLabel(), $e->getMessage()), 0, $e);
        }
    }

    /**
     * Fehlerantworten können den gesendeten Text wiedergeben: LibreTranslate hängt an „Cannot translate
     * text“ die Meldung der Übersetzungsbibliothek an. Ins Log kommt deshalb nur ein Fehlercode aus
     * Ziffern (Azure); die ganze Antwort liest der Aufrufer über ApiException::getContent().
     */
    protected function handleErrorResponse(ResponseInterface $response): never {
        try {
            parent::handleErrorResponse($response);
        } catch (ApiException $e) {
            $codes = array_filter($e->getErrorCodes(), is_numeric(...));

            throw $e->withholdContentFromLog(self::ANSWER_WITHHELD . ($codes === [] ? '' : ' Fehlercode ' . implode(', ', $codes)));
        }
    }

    /**
     * Teilt Texte so auf, dass jeder Stapel die Grenzen des Anbieters für Anzahl und Größe einhält.
     * Ein einzelner Text über der Größengrenze geht allein hinaus: Zerteilt würde er anders
     * übersetzt, abweisen muss ihn der Anbieter.
     *
     * @template T
     * @param list<T> $items
     * @param Closure(T): int $size
     * @return list<non-empty-list<T>>
     */
    protected static function batches(array $items, int $maxCount, int $maxSize, Closure $size): array {
        $batches = [];
        $batch = [];
        $batchSize = 0;
        foreach ($items as $item) {
            $itemSize = $size($item);
            if ($batch !== [] && (count($batch) >= $maxCount || $batchSize + $itemSize > $maxSize)) {
                $batches[] = $batch;
                $batch = [];
                $batchSize = 0;
            }
            $batch[] = $item;
            $batchSize += $itemSize;
        }
        if ($batch !== []) {
            $batches[] = $batch;
        }

        return $batches;
    }

    /**
     * Übersetzt Stapel für Stapel. Die gelungenen sind abgerechnet, deshalb trägt der Fehler eines
     * späteren ihre Ergebnisse weiter.
     *
     * @template T
     * @param list<T> $batches
     * @param Closure(T): list<TranslationResult> $translate
     * @return list<TranslationResult>
     */
    protected static function translateBatches(array $batches, Closure $translate): array {
        $results = [];
        foreach ($batches as $batch) {
            try {
                array_push($results, ...$translate($batch));
            } catch (TranslationException $e) {
                throw $e->withPartialResults($results);
            }
        }

        return $results;
    }

    /**
     * HTTP-Fehler -> Port-Exception; Provider können Sonderfälle ergänzen
     * (z.B. DeepL-Kontingent 456).
     */
    protected function translateApiException(ApiException $e): TranslationException {
        $label = $this->providerLabel();
        $code = $e->getCode();

        return match (true) {
            $code === 401 || $code === 403 => new TranslationException(sprintf('%s-Authentifizierung fehlgeschlagen (HTTP %d) — API-Key prüfen', $label, $code), $code, $e),
            $code === 429 => new TranslationException(sprintf('%s-Rate-Limit erreicht (HTTP 429)', $label), 429, $e),
            default => new TranslationException(sprintf('%s-Fehler HTTP %d: %s', $label, $code, $e->getMessage()), $code, $e),
        };
    }

    /**
     * Frühe, klare Fehlermeldung statt eines API-Fehlers — nur für Provider
     * mit statischer Sprachliste sinnvoll (lazy geladene Listen würden hier
     * einen zusätzlichen API-Aufruf provozieren).
     *
     * @param list<string> $supported
     */
    protected function assertSupportedTargetLanguage(string $targetLang, array $supported): void {
        if (!in_array(strtolower($targetLang), $supported, true)) {
            throw new UnsupportedLanguageException(sprintf(
                'Zielsprache "%s" wird von %s nicht unterstützt (verfügbar: %s)',
                $targetLang,
                $this->providerLabel(),
                implode(', ', $supported)
            ));
        }
    }

    /**
     * @return array<array-key, mixed>
     */
    protected function decodeJsonResponse(ResponseInterface $response): array {
        try {
            $decoded = JsonHelper::decode((string) $response->getBody());
        } catch (InvalidArgumentException $e) {
            // Die Ursache nennt den JSON-Fehler, wie vor der Umstellung auf den Helfer
            $cause = $e->getPrevious() ?? $e;
            throw new TranslationException(sprintf('%s-Antwort ist kein gültiges JSON: %s', $this->providerLabel(), $cause->getMessage()), 0, $cause);
        }

        if (!is_array($decoded)) {
            throw new TranslationException(sprintf('%s-Antwort hat ein unerwartetes Format', $this->providerLabel()));
        }

        return $decoded;
    }
}
