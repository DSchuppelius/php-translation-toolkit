<?php
/*
 * Created on   : Sat Aug 15 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : AzureTranslatorProvider.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace TranslationToolkit\Providers;

use APIToolkit\API\Authentication\ApiKeyAuthentication;
use APIToolkit\Exceptions\ApiException;
use CommonToolkit\Helper\Data\StringHelper;
use GuzzleHttp\Client as HttpClient;
use Psr\Log\LoggerInterface;
use TranslationToolkit\Entities\{GlossaryEntry, TranslateOptions, TranslationResult};
use TranslationToolkit\Enums\TextFormat;
use TranslationToolkit\Exceptions\{QuotaExceededException, TranslationException};
use TranslationToolkit\Helper\GlossaryMatcher;

/**
 * Azure Translator (REST v3.0): `POST /translate` mit
 * `Ocp-Apim-Subscription-Key` und — bei regionalen Ressourcen — zusätzlich
 * `Ocp-Apim-Subscription-Region`.
 *
 * Terminologie wird deterministisch je Request über Dynamic-Dictionary-Markup
 * erzwungen (`<mstrans:dictionary translation="…">Begriff</mstrans:dictionary>`);
 * ein Glossar-Sync entfällt. Mit gesetztem Glossar geht die Anfrage als
 * `textType=html` hinaus; Klartext wird dafür kodiert und die Antwort samt
 * Umbrüchen und Leerzeichen zurückgewandelt.
 */
class AzureTranslatorProvider extends AbstractHttpTranslationProvider {
    public const NAME = 'azure_translator';

    private const API_VERSION = '3.0';
    private const DEFAULT_BASE_URL = 'https://api.cognitive.microsofttranslator.com';

    /** Maximale Textanzahl pro /translate-Request laut Azure-API */
    private const MAX_BATCH_SIZE = 100;

    /** Maximale Zeichenzahl pro /translate-Request über alle Texte, Markup eingeschlossen */
    private const MAX_REQUEST_CHARACTERS = 50_000;

    /** Fehlercode für ein verbrauchtes Freikontingent (HTTP 403) */
    private const ERROR_FREE_QUOTA_EXCEEDED = '403001';

    /**
     * Leerraum, der in HTML verloren ginge: am Rand und um Umbrüche und Tabulatoren. Er reist als
     * `<br/>` und wird danach aus dem Original eingesetzt.
     */
    private const LAYOUT_SPACE = '/(?<!\s)(?:^\s+|\s*[\r\n\t\f]\s*|\s+\z)/u';

    private const NO_BREAK_SPACE = "\u{00A0}";

    /** @var list<string>|null Lazy von /languages geholt */
    private ?array $targetLanguages = null;

    public function __construct(
        #[\SensitiveParameter]
        private readonly string $apiKey,
        private readonly ?string $region = null,
        ?string $baseUrl = null,
        ?LoggerInterface $logger = null,
        ?HttpClient $httpClient = null,
    ) {
        parent::__construct(rtrim($baseUrl ?: self::DEFAULT_BASE_URL, '/'), $logger, false, $httpClient);

        if ($this->isAvailable()) {
            $this->setAuthentication(new ApiKeyAuthentication(
                $apiKey,
                'Ocp-Apim-Subscription-Key',
                $region !== null && $region !== '' ? ['Ocp-Apim-Subscription-Region' => $region] : []
            ));
        }
    }

    protected function providerLabel(): string {
        return 'Azure Translator';
    }

    public function getName(): string {
        return self::NAME;
    }

    public function isAvailable(): bool {
        return trim($this->apiKey) !== '';
    }

    public function supportsGlossary(): bool {
        return true;
    }

    public function preflight(): void {
        // Billigster echter Aufruf mit Schlüsselprüfung (4 Zeichen).
        $this->assertAvailable();
        $this->send('POST', $this->translatePath('en', null, false), ['json' => [['Text' => 'ping']]]);
    }

    public function translate(
        string $text,
        string $targetLang,
        ?string $sourceLang = null,
        ?TranslateOptions $options = null,
    ): TranslationResult {
        return $this->translateBatch([$text], $targetLang, $sourceLang, $options)[0];
    }

    public function translateBatch(
        array $texts,
        string $targetLang,
        ?string $sourceLang = null,
        ?TranslateOptions $options = null,
    ): array {
        $this->assertAvailable();

        if ($texts === []) {
            return [];
        }

        $options ??= new TranslateOptions;
        $entries = $options->glossaryEntries();
        $matcher = new GlossaryMatcher($entries);
        $html = $options->format === TextFormat::Html;
        $path = $this->translatePath($targetLang, $sourceLang, $html || $entries !== []);

        $items = array_map(
            static fn (string $text): array => ['source' => $text, 'sent' => match (true) {
                $entries === [] => $text,
                $html => $matcher->replaceInHtml($text, self::dictionaryTag(...)),
                default => self::plainTextToHtml($text, $matcher),
            }],
            $texts
        );
        $batches = self::batches($items, self::MAX_BATCH_SIZE, self::MAX_REQUEST_CHARACTERS, static fn (array $item): int => self::billedLength($item['sent']));

        return self::translateBatches($batches, function (array $batch) use ($path, $targetLang, $entries, $html): array {
            $data = $this->decodeJsonResponse($this->send('POST', $path, [
                'json' => array_map(static fn (array $item): array => ['Text' => $item['sent']], $batch),
            ]));
            if (count($data) !== count($batch)) {
                throw new TranslationException('Unerwartete Azure-Antwort: Anzahl der Übersetzungen passt nicht zur Anfrage');
            }

            $results = [];
            foreach ($batch as $i => ['source' => $text]) {
                $element = $data[$i] ?? null;
                if (!is_array($element)) {
                    throw new TranslationException('Unerwartete Azure-Antwort: leeres Ergebnis-Element');
                }

                $translated = $element['translations'][0]['text'] ?? null;
                if (!is_string($translated)) {
                    throw new TranslationException('Unerwartete Azure-Antwort: translations[0].text fehlt');
                }

                $detected = $element['detectedLanguage']['language'] ?? null;

                $results[] = new TranslationResult(
                    text: $entries === [] || $html ? $translated : self::htmlToPlainText($translated, $text),
                    sourceText: $text,
                    targetLang: strtolower($targetLang),
                    detectedSourceLang: is_string($detected) && $detected !== '' ? strtolower($detected) : null,
                    provider: self::NAME,
                    charCount: mb_strlen($text),
                    fromCache: false,
                    deterministicTerminology: $entries !== [],
                );
            }

            return $results;
        });
    }

    /** Länge nach der Zählweise von Azure: Zeichen außerhalb der BMP (Emoji, seltene Schriftzeichen) zählen doppelt. */
    private static function billedLength(string $text): int {
        return intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }

    /**
     * Zielsprachen laut `/languages` (öffentlich, ohne Schlüssel); Ergebnis
     * wird für die Lebensdauer der Instanz gemerkt.
     */
    public function getSupportedTargetLanguages(): array {
        if ($this->targetLanguages !== null) {
            return $this->targetLanguages;
        }

        $data = $this->decodeJsonResponse($this->send(
            'GET',
            '/languages?' . http_build_query(['api-version' => self::API_VERSION, 'scope' => 'translation'])
        ));

        $translation = $data['translation'] ?? null;
        if (!is_array($translation)) {
            throw new TranslationException('Unerwartete Azure-Antwort: translation-Abschnitt fehlt');
        }

        $codes = array_map(strtolower(...), array_map(strval(...), array_keys($translation)));
        sort($codes);

        return $this->targetLanguages = $codes;
    }

    private function translatePath(string $targetLang, ?string $sourceLang, bool $html): string {
        $query = [
            'api-version' => self::API_VERSION,
            'to' => strtolower($targetLang),
        ];
        if ($sourceLang !== null && $sourceLang !== '') {
            $query['from'] = strtolower($sourceLang);
        }
        if ($html) {
            $query['textType'] = 'html';
        }

        return '/translate?' . http_build_query($query);
    }

    /**
     * Fundstelle in Dictionary-Markup einfassen. Sie bleibt im Text stehen — Azure ersetzt sie
     * durch die vorgegebene Übersetzung.
     */
    private static function dictionaryTag(string $found, GlossaryEntry $entry): string {
        return sprintf(
            '<mstrans:dictionary translation="%s">%s</mstrans:dictionary>',
            htmlspecialchars($entry->translation, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            GlossaryMatcher::escape($found)
        );
    }

    /** Klartext als HTML mit eingefassten Begriffen; Gegenstück ist {@see self::htmlToPlainText()}. */
    private static function plainTextToHtml(string $text, GlossaryMatcher $matcher): string {
        $matcher = $matcher->narrowedTo($text);
        // HTML zieht mehrere Leerzeichen zu einem zusammen
        $encode = static fn (string $part): string => preg_replace('/(?<= ) /', self::NO_BREAK_SPACE, GlossaryMatcher::escape($part)) ?? $part;

        return implode('<br/>', array_map(
            static fn (string $line): string => $matcher->replaceInText($line, self::dictionaryTag(...), $encode),
            preg_split(self::LAYOUT_SPACE, $text) ?: [$text]
        ));
    }

    private static function htmlToPlainText(string $html, string $source): string {
        $lines = array_map(StringHelper::htmlEntitiesToText(...), preg_split('~(?<!\s)\s*<br\s*/?>\s*~iu', $html) ?: [$html]);
        preg_match_all(self::LAYOUT_SPACE, $source, $matches);
        // Bei abweichender Zahl der Umbrüche ist die Zuordnung zum Original offen
        $gaps = count($matches[0]) === count($lines) - 1 ? $matches[0] : array_fill(0, count($lines) - 1, "\n");

        $text = (string) array_shift($lines);
        foreach ($lines as $i => $line) {
            $text .= $gaps[$i] . $line;
        }

        // Geschützte Leerzeichen stammen nur dann sicher aus plainTextToHtml(), wenn das Original keine hatte
        return str_contains($source, '  ') && !str_contains($source, self::NO_BREAK_SPACE)
            ? str_replace(self::NO_BREAK_SPACE, ' ', $text)
            : $text;
    }

    protected function translateApiException(ApiException $e): TranslationException {
        if (in_array(self::ERROR_FREE_QUOTA_EXCEEDED, $e->getErrorCodes(), true)) {
            return new QuotaExceededException(sprintf('Azure-Translator-Freikontingent erschöpft (HTTP %d)', $e->getCode()), $e->getCode(), $e);
        }

        return parent::translateApiException($e);
    }

    private function assertAvailable(): void {
        if (!$this->isAvailable()) {
            throw new TranslationException('Azure-Translator-Schlüssel ist nicht konfiguriert');
        }
    }
}
