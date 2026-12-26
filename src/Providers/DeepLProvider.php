<?php
/*
 * Created on   : Sat Aug 15 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : DeepLProvider.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace TranslationToolkit\Providers;

use APIToolkit\API\Authentication\ApiKeyAuthentication;
use APIToolkit\Exceptions\ApiException;
use CommonToolkit\Helper\Data\{JsonHelper, StringHelper};
use GuzzleHttp\Client as HttpClient;
use Psr\Log\LoggerInterface;
use TranslationToolkit\Contracts\Interfaces\GlossaryIdStoreInterface;
use TranslationToolkit\Entities\{GlossaryEntry, TranslateOptions, TranslationResult};
use TranslationToolkit\Enums\{Formality, TextFormat};
use TranslationToolkit\Exceptions\{QuotaExceededException, TranslationException};
use TranslationToolkit\Stores\InMemoryGlossaryIdStore;

/**
 * DeepL-Provider auf Basis der REST-API v2, gebaut auf dem api-toolkit
 * (Retry mit Backoff, Rate-Limit-Handling, Auth-Abstraktion, Log-Redaktion).
 *
 * Free-Keys (Suffix ":fx") werden automatisch gegen api-free.deepl.com
 * aufgelöst, alle anderen gegen api.deepl.com. Für Tests kann ein
 * vorbereiteter Guzzle-Client (MockHandler) injiziert werden.
 *
 * Terminologie wird über multilinguale v3-Glossare deterministisch erzwungen:
 * ein Glossar je Store, dessen Dictionary je Sprachpaar bei jedem Aufruf
 * idempotent voll ersetzt wird (damit wirken auch Löschungen sofort). DeepL
 * verlangt dafür eine **explizite Quellsprache** — ohne `sourceLang` bleibt
 * das Glossar ungenutzt und das Ergebnis meldet
 * `deterministicTerminology === false`.
 */
class DeepLProvider extends AbstractHttpTranslationProvider {
    public const NAME = 'deepl';

    private const API_URL_PRO = 'https://api.deepl.com';
    private const API_URL_FREE = 'https://api-free.deepl.com';

    /** DeepL-Kontingent erschöpft (nicht-standardisierter Statuscode) */
    private const HTTP_QUOTA_EXCEEDED = 456;

    private const HTTP_NOT_FOUND = 404;

    /** Maximale Textanzahl pro /v2/translate-Request laut DeepL-API */
    private const MAX_BATCH_SIZE = 50;

    /** DeepL begrenzt die ganze Anfrage auf 128 KiB; der Abstand deckt Kopfzeilen und übrige Parameter. */
    private const MAX_TEXT_BYTES = 120 * 1024;

    /** @var list<string> DeepL-Zielsprachen (ISO 639-1 und regionale Varianten, Stand 2026) */
    private const TARGET_LANGUAGES = [
        'ar', 'bg', 'cs', 'da', 'de', 'de-ch', 'de-de', 'el', 'en', 'en-gb', 'en-us',
        'es', 'es-419', 'es-es', 'et', 'fi', 'fr', 'fr-ca', 'fr-fr', 'he', 'hu', 'id',
        'it', 'ja', 'ko', 'lt', 'lv', 'nb', 'nl', 'pl', 'pt', 'pt-br', 'pt-pt', 'ro',
        'ru', 'sk', 'sl', 'sv', 'th', 'tr', 'uk', 'vi', 'zh', 'zh-hans', 'zh-hant',
    ];

    private readonly GlossaryIdStoreInterface $glossaryIdStore;

    public function __construct(
        #[\SensitiveParameter]
        private readonly string $apiKey,
        ?string $baseUrl = null,
        ?LoggerInterface $logger = null,
        ?HttpClient $httpClient = null,
        ?GlossaryIdStoreInterface $glossaryIdStore = null,
        private readonly string $glossaryName = 'translation-toolkit',
    ) {
        parent::__construct(
            $baseUrl ?? (str_ends_with($apiKey, ':fx') ? self::API_URL_FREE : self::API_URL_PRO),
            $logger,
            false,
            $httpClient
        );

        $this->glossaryIdStore = $glossaryIdStore ?? new InMemoryGlossaryIdStore;

        if ($this->isAvailable()) {
            $this->setAuthentication(new ApiKeyAuthentication('DeepL-Auth-Key ' . $apiKey, 'Authorization'));
        }
    }

    protected function providerLabel(): string {
        return 'DeepL';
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

    public function getSupportedTargetLanguages(): array {
        return self::TARGET_LANGUAGES;
    }

    public function preflight(): void {
        $this->getUsage();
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
        $this->assertSupportedTargetLanguage($targetLang, self::TARGET_LANGUAGES);

        if ($texts === []) {
            return [];
        }

        $options ??= new TranslateOptions;
        $glossaryId = $this->syncGlossary($sourceLang, $targetLang, $options);
        $resynced = false;

        // Gemessen wird das JSON der Anfrage: Umlaute und Kyrillisch stehen darin als \uXXXX.
        $batches = self::batches($texts, self::MAX_BATCH_SIZE, self::MAX_TEXT_BYTES, static fn (string $text): int => strlen(JsonHelper::tryEncode($text) ?? '') + 1);

        return self::translateBatches($batches, function (array $chunk) use ($targetLang, $sourceLang, $options, &$glossaryId, &$resynced): array {
            $payload = [
                'text' => $chunk,
                'target_lang' => strtoupper($targetLang),
            ];
            if ($sourceLang !== null && $sourceLang !== '') {
                $payload['source_lang'] = strtoupper($sourceLang);
            }
            if ($options->format === TextFormat::Html) {
                $payload['tag_handling'] = 'html';
            }
            if ($options->formality !== Formality::Default) {
                $payload['formality'] = 'prefer_' . $options->formality->value;
            }
            if ($glossaryId !== null) {
                $payload['glossary_id'] = $glossaryId;
            }

            try {
                $response = $this->send('POST', '/v2/translate', ['json' => $payload]);
            } catch (TranslationException $e) {
                // Das gemerkte Glossar ist gelöscht oder gehört zu einem anderen Konto. Der Abgleich
                // prüft das am Glossar selbst; ein 404 aus anderem Grund legt so kein neues an.
                if ($e->getCode() !== self::HTTP_NOT_FOUND || $glossaryId === null || $resynced) {
                    throw $e;
                }
                $resynced = true;
                $glossaryId = $this->syncGlossary($sourceLang, $targetLang, $options, force: true);
                $response = $this->send('POST', '/v2/translate', ['json' => ['glossary_id' => $glossaryId] + $payload]);
            }

            $data = $this->decodeJsonResponse($response);
            $translations = $data['translations'] ?? null;
            if (!is_array($translations) || count($translations) !== count($chunk)) {
                throw new TranslationException('Unerwartete DeepL-Antwort: Anzahl der Übersetzungen passt nicht zur Anfrage');
            }

            $results = [];
            foreach ($chunk as $i => $text) {
                $translation = $translations[$i] ?? null;
                if (!is_array($translation) || !isset($translation['text']) || !is_string($translation['text'])) {
                    throw new TranslationException('Unerwartete DeepL-Antwort: translations[' . $i . '].text fehlt');
                }

                $detected = $translation['detected_source_language'] ?? null;

                $results[] = new TranslationResult(
                    text: $translation['text'],
                    sourceText: $text,
                    targetLang: strtolower($targetLang),
                    detectedSourceLang: is_string($detected) && $detected !== '' ? strtolower($detected) : null,
                    provider: self::NAME,
                    charCount: mb_strlen($text),
                    fromCache: false,
                    deterministicTerminology: $glossaryId !== null,
                );
            }

            return $results;
        });
    }

    /**
     * Zeichenverbrauch des DeepL-Kontos (GET /v2/usage).
     *
     * @return array{characterCount: int, characterLimit: int}
     */
    public function getUsage(): array {
        $this->assertAvailable();

        $data = $this->decodeJsonResponse($this->send('GET', '/v2/usage'));

        return [
            'characterCount' => (int) ($data['character_count'] ?? 0),
            'characterLimit' => (int) ($data['character_limit'] ?? 0),
        ];
    }

    /**
     * Idempotenter Glossar-Sync (v3, multilingual): das Dictionary des
     * Sprachpaars wird voll ersetzt; ist das gemerkte Glossar remote
     * verschwunden (404), wird ein neues angelegt und die ID im Store abgelegt.
     *
     * @param bool $force auch bei unverändertem Fingerprint abgleichen
     * @return string|null Glossar-ID oder null, wenn kein Glossar greift
     */
    private function syncGlossary(?string $sourceLang, string $targetLang, TranslateOptions $options, bool $force = false): ?string {
        $entries = $options->glossaryEntries();
        if ($entries === [] || $sourceLang === null || $sourceLang === '') {
            return null;
        }

        // Ein Dictionary der Grundsprache gilt für alle ihre Varianten. Beides nebeneinander
        // (EN und EN-GB) lehnt DeepL in einem Glossar ab.
        $dictionaryLang = explode('-', strtoupper($targetLang))[0];
        $tsv = self::toTsv($entries);
        $fingerprint = hash('sha256', strtoupper($sourceLang) . '|' . $dictionaryLang . '|' . $tsv);

        // Unverändertes Glossar -> kein Remote-Sync nötig (spart pro
        // Übersetzung einen PUT; der Fingerprint überlebt in persistenten
        // Stores auch Prozessgrenzen)
        $glossaryId = $this->glossaryIdStore->get();
        if (!$force && $glossaryId !== null && $glossaryId !== '' && $this->glossaryIdStore->getSyncedFingerprint() === $fingerprint) {
            return $glossaryId;
        }

        $dictionary = [
            'source_lang' => strtoupper($sourceLang),
            'target_lang' => $dictionaryLang,
            'entries' => $tsv,
            'entries_format' => 'tsv',
        ];

        if ($glossaryId !== null && $glossaryId !== '') {
            try {
                $this->send('PUT', '/v3/glossaries/' . rawurlencode($glossaryId) . '/dictionaries', ['json' => $dictionary]);
                $this->glossaryIdStore->setSyncedFingerprint($fingerprint);

                return $glossaryId;
            } catch (TranslationException $e) {
                // Nur ein verschwundenes Glossar wird neu angelegt. Nach einer Störung oder einem
                // Rechtefehler bliebe das alte verwaist im Konto liegen.
                if ($e->getCode() !== self::HTTP_NOT_FOUND) {
                    throw $e;
                }
            }
        }

        $data = $this->decodeJsonResponse($this->send('POST', '/v3/glossaries', [
            'json' => ['name' => $this->glossaryName, 'dictionaries' => [$dictionary]],
        ]));

        $glossaryId = $data['glossary_id'] ?? null;
        if (!is_string($glossaryId) || $glossaryId === '') {
            throw new TranslationException('Glossar-Anlage ohne glossary_id beantwortet');
        }

        $this->glossaryIdStore->set($glossaryId);
        $this->glossaryIdStore->setSyncedFingerprint($fingerprint);

        return $glossaryId;
    }

    /**
     * TSV-Zeilen „Begriff<TAB>Übersetzung". DeepL lehnt Umbrüche, Tabulatoren und Leerraum am Rand
     * ab, ebenso einen Begriff, der danach zweimal vorkommt; es gilt der erste.
     *
     * @param list<GlossaryEntry> $entries
     */
    private static function toTsv(array $entries): string {
        $lines = [];
        foreach ($entries as $entry) {
            $term = StringHelper::normalizeWhitespace($entry->term, true);
            $lines[$term] ??= $term . "\t" . StringHelper::normalizeWhitespace($entry->translation, true);
        }

        return implode("\n", $lines);
    }

    private function assertAvailable(): void {
        if (!$this->isAvailable()) {
            throw new TranslationException('DeepL-API-Key ist nicht konfiguriert');
        }
    }

    protected function translateApiException(ApiException $e): TranslationException {
        if ($e->getCode() === self::HTTP_QUOTA_EXCEEDED) {
            return new QuotaExceededException('DeepL-Zeichenkontingent erschöpft (HTTP 456)', self::HTTP_QUOTA_EXCEEDED, $e);
        }

        return parent::translateApiException($e);
    }
}
