<?php
/*
 * Created on   : Sat Aug 15 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : CompositeProvider.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace TranslationToolkit\Providers;

use ERRORToolkit\Traits\ErrorLog;
use TranslationToolkit\Contracts\Interfaces\TranslationProviderInterface;
use TranslationToolkit\Entities\{TranslateOptions, TranslationResult};
use TranslationToolkit\Exceptions\{QuotaExceededException, TranslationException, UnsupportedLanguageException};

/**
 * Fallback-Kette über mehrere Provider: Aufrufe gehen an den ersten
 * verfügbaren Provider; scheitert er mit einer TranslationException, kommt
 * der nächste an die Reihe (z.B. LibreTranslate self-hosted -> DeepL):
 *
 * - Fällt der Provider vorübergehend aus (Störung, Rate-Limit, Kontingent),
 *   trägt das Ergebnis des Ersatzes {@see TranslationResult::$fallback}.
 * - Weist er die Anfrage ab (Sprache, Eingabe), übersetzt der nächste regulär.
 *   Eine Umschrift ({@see TransliterationProvider}) ersetzt das nicht: Der
 *   Fehler bliebe hinter unübersetztem Text verborgen.
 * - Lehnt er den Zugang ab (HTTP 401/403), endet die Kette mit diesem Fehler.
 *   Ein falscher Schlüssel heilt nicht von selbst und fiele sonst nie auf.
 *
 * Der Name ist die stabile Verkettung aller Provider-Namen — er geht in den
 * Cache-Schlüssel ein und darf sich nicht danach richten, wer im Einzelfall
 * übersetzt hat. Das Ergebnis selbst trägt den tatsächlichen Provider.
 */
final class CompositeProvider implements TranslationProviderInterface {
    use ErrorLog;

    /** @var list<TranslationProviderInterface> */
    private readonly array $providers;

    public function __construct(TranslationProviderInterface ...$providers) {
        if ($providers === []) {
            throw new TranslationException('CompositeProvider benötigt mindestens einen Provider');
        }

        $this->providers = array_values($providers);
    }

    public function getName(): string {
        return implode('+', array_map(
            static fn (TranslationProviderInterface $p): string => $p->getName(),
            $this->providers
        ));
    }

    public function isAvailable(): bool {
        foreach ($this->providers as $provider) {
            if ($provider->isAvailable()) {
                return true;
            }
        }

        return false;
    }

    public function supportsGlossary(): bool {
        foreach ($this->providers as $provider) {
            if ($provider->isAvailable() && $provider->supportsGlossary()) {
                return true;
            }
        }

        return false;
    }

    public function preflight(): void {
        $this->attempt(static function (TranslationProviderInterface $provider): bool {
            $provider->preflight();

            return true;
        });
    }

    public function translate(
        string $text,
        string $targetLang,
        ?string $sourceLang = null,
        ?TranslateOptions $options = null,
    ): TranslationResult {
        return $this->attempt(static function (TranslationProviderInterface $provider, bool $fallback) use ($text, $targetLang, $sourceLang, $options): TranslationResult {
            $result = $provider->translate($text, $targetLang, $sourceLang, $options);

            return $fallback ? $result->with(fallback: true) : $result;
        });
    }

    /**
     * Scheitert ein Provider mitten im Stapel, übernimmt der nächste nur die Texte, die noch fehlen.
     */
    public function translateBatch(
        array $texts,
        string $targetLang,
        ?string $sourceLang = null,
        ?TranslateOptions $options = null,
    ): array {
        return $this->attempt(static function (TranslationProviderInterface $provider, bool $fallback, array $done) use ($texts, $targetLang, $sourceLang, $options): array {
            $mark = static fn (TranslationResult $result): TranslationResult => $fallback ? $result->with(fallback: true) : $result;

            try {
                return [...$done, ...array_map($mark, $provider->translateBatch(array_slice($texts, count($done)), $targetLang, $sourceLang, $options))];
            } catch (TranslationException $e) {
                throw $e->withPartialResults([...$done, ...array_map($mark, $e->getPartialResults())]);
            }
        });
    }

    /**
     * Vereinigung der Zielsprachen aller verfügbaren Provider; Provider,
     * deren Liste nicht abrufbar ist, werden übersprungen.
     */
    public function getSupportedTargetLanguages(): array {
        $languages = [];
        $lastError = null;

        foreach ($this->providers as $provider) {
            if (!$provider->isAvailable()) {
                continue;
            }

            try {
                $languages = array_merge($languages, $provider->getSupportedTargetLanguages());
            } catch (TranslationException $e) {
                $lastError = $e;
            }
        }

        if ($languages === []) {
            throw $lastError ?? new TranslationException('Kein Übersetzungs-Provider verfügbar');
        }

        $languages = array_values(array_unique($languages));
        sort($languages);

        return $languages;
    }

    /**
     * Führt den Aufruf beim ersten verfügbaren Provider aus und fällt bei
     * TranslationExceptions auf die nächsten zurück (Regeln: siehe Klasse).
     * $call erhält neben dem Provider, ob ein vorrangiger ausgefallen ist, und
     * die Ergebnisse, die bis dahin vorliegen.
     *
     * @template T
     * @param callable(TranslationProviderInterface, bool, list<TranslationResult>): T $call
     * @return T
     */
    private function attempt(callable $call): mixed {
        $lastError = null;
        $fallback = false;

        foreach ($this->providers as $provider) {
            if (!$provider->isAvailable()) {
                continue;
            }

            // Abgewiesen, nicht ausgefallen: Eine Umschrift verdeckte den Fehler nur
            if ($lastError !== null && !$fallback && $provider instanceof TransliterationProvider) {
                continue;
            }

            try {
                return $call($provider, $fallback, $lastError?->getPartialResults() ?? []);
            } catch (TranslationException $e) {
                if (self::isAccessDenied($e)) {
                    throw $e;
                }

                $lastError = $e;
                $fallback = $fallback || !self::isRejection($e);
                self::logWarning(sprintf(
                    'Übersetzungs-Provider "%s" fehlgeschlagen, versuche nächsten: %s',
                    $provider->getName(),
                    $e->getMessage()
                ));
            }
        }

        throw $lastError ?? new TranslationException('Kein Übersetzungs-Provider verfügbar');
    }

    private static function isAccessDenied(TranslationException $e): bool {
        return in_array($e->getCode(), [401, 403], true) && !$e instanceof QuotaExceededException;
    }

    /** Abgewiesen hat der Provider die Anfrage selbst; 408, 429 und ein verbrauchtes Kontingent sind vorübergehend. */
    private static function isRejection(TranslationException $e): bool {
        if ($e instanceof UnsupportedLanguageException) {
            return true;
        }

        return $e->getCode() >= 400 && $e->getCode() < 500
            && !in_array($e->getCode(), [408, 429], true)
            && !$e instanceof QuotaExceededException;
    }
}
