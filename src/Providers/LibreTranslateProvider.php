<?php
/*
 * Created on   : Sat Aug 15 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : LibreTranslateProvider.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace TranslationToolkit\Providers;

use CommonToolkit\Helper\Data\IPHelper;
use GuzzleHttp\Client as HttpClient;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use TranslationToolkit\Entities\{GlossaryEntry, TranslateOptions, TranslationResult};
use TranslationToolkit\Enums\TextFormat;
use TranslationToolkit\Exceptions\TranslationException;
use TranslationToolkit\Helper\GlossaryMatcher;

/**
 * LibreTranslate (selbst gehostet): On-Premise-Übersetzung ohne natives
 * Glossar. Terminologie wird stattdessen über Token-Maskierung erzwungen —
 * Glossarbegriffe werden vor dem Aufruf durch übersetzungsstabile Token
 * ersetzt und danach durch die Zielübersetzung. Verliert der Dienst ein Token,
 * meldet das Ergebnis `deterministicTerminology === false`. Qualitativ unter
 * DeepL/Azure (Pivot über Englisch).
 *
 * Der API-Key ist optional (öffentliche Instanzen ohne Schlüssel), weshalb
 * dieser Provider — anders als DeepL/Azure — immer als verfügbar gilt.
 *
 * Texte und Schlüssel stehen im Anfragekörper. Unverschlüsseltes HTTP ist deshalb
 * nur zu localhost und ins eigene Netz erlaubt, sonst verlangt der Provider https.
 */
class LibreTranslateProvider extends AbstractHttpTranslationProvider {
    public const NAME = 'libretranslate';

    private const DEFAULT_BASE_URL = 'http://localhost:5000';

    /** Endungen, die nur ein eigenes Netz auflöst (nicht öffentlich vergeben). */
    private const PRIVATE_NETWORK_SUFFIXES = ['.localhost', '.local', '.internal', '.intern', '.lan', '.home', '.home.arpa', '.corp'];

    /** Anfang der Maskierungs-Token (XLTTERM0X): bewusst ohne Sonderzeichen, damit MT sie nicht zerlegt. */
    private const TOKEN_PREFIX = 'XLTTERM';

    /** @var list<string>|null Lazy von /languages geholt */
    private ?array $targetLanguages = null;

    /**
     * @param bool $allowInsecureHttp Unverschlüsseltes HTTP auch zu Hosts zulassen, die nicht als eigenes Netz
     *                                erkennbar sind (öffentlich klingender Name, der auf eine interne Adresse zeigt)
     */
    public function __construct(
        ?string $baseUrl = null,
        #[\SensitiveParameter]
        private readonly ?string $apiKey = null,
        ?LoggerInterface $logger = null,
        ?HttpClient $httpClient = null,
        private readonly bool $allowInsecureHttp = false,
    ) {
        parent::__construct(rtrim($baseUrl ?: self::DEFAULT_BASE_URL, '/'), $logger, false, $httpClient);
    }

    protected function providerLabel(): string {
        return 'LibreTranslate';
    }

    public function getName(): string {
        return self::NAME;
    }

    public function isAvailable(): bool {
        return true;
    }

    public function supportsGlossary(): bool {
        return true;
    }

    /**
     * Prüft vor jeder Anfrage, denn die Adresse lässt sich nachträglich setzen (setBaseUrl()).
     */
    protected function send(string $method, string $path, array $options = []): ResponseInterface {
        if (!$this->allowInsecureHttp && self::isInsecureRemoteUrl($this->getBaseUrl())) {
            throw new TranslationException('LibreTranslate-Adresse ohne TLS: Texte und API-Key gingen unverschlüsselt an einen fremden Host — https verwenden');
        }

        return parent::send($method, $path, $options);
    }

    /**
     * Ob die Adresse unverschlüsselt aus dem eigenen Netz hinausführt. Zum eigenen Netz zählen
     * localhost, private und reservierte IP-Adressen, Namen ohne Punkt (Container, Rechnername)
     * und nicht öffentlich vergebene Endungen. Der Name wird nicht aufgelöst.
     */
    private static function isInsecureRemoteUrl(string $url): bool {
        if (strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'http') {
            return false;
        }

        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[].'));
        if (IPHelper::isValidIP($host)) {
            return IPHelper::isPublicIP($host);
        }
        if (!str_contains($host, '.')) {
            return false;
        }

        foreach (self::PRIVATE_NETWORK_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return false;
            }
        }

        return true;
    }

    public function preflight(): void {
        $this->send('GET', '/languages');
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
        if ($texts === []) {
            return [];
        }

        $options ??= new TranslateOptions;
        $matcher = new GlossaryMatcher($options->glossaryEntries());
        $html = $options->format === TextFormat::Html;

        $maskedTexts = [];
        $prefixes = [];
        $translations = [];
        foreach ($texts as $i => $text) {
            $prefixes[$i] = self::unusedPrefix($text);
            [$maskedTexts[$i], $translations[$i]] = self::maskTerms($text, $matcher, $prefixes[$i], $html);
        }

        $payload = [
            'q' => $maskedTexts,
            'source' => $sourceLang !== null && $sourceLang !== '' ? strtolower($sourceLang) : 'auto',
            'target' => strtolower($targetLang),
            'format' => $html ? 'html' : 'text',
        ];
        if ($this->apiKey !== null && trim($this->apiKey) !== '') {
            $payload['api_key'] = $this->apiKey;
        }

        $data = $this->decodeJsonResponse($this->send('POST', '/translate', ['json' => $payload]));

        // Bei Array-q liefert LibreTranslate translatedText/detectedLanguage als Arrays
        $translatedTexts = $data['translatedText'] ?? null;
        if (!is_array($translatedTexts) || count($translatedTexts) !== count($texts)) {
            throw new TranslationException('Unerwartete LibreTranslate-Antwort: translatedText passt nicht zur Anfrage');
        }

        $detectedLanguages = $data['detectedLanguage'] ?? [];

        $results = [];
        foreach ($texts as $i => $text) {
            $translated = $translatedTexts[$i] ?? null;
            if (!is_string($translated)) {
                throw new TranslationException('Unerwartete LibreTranslate-Antwort: translatedText[' . $i . '] fehlt');
            }

            [$restored, $complete] = self::restoreTerms($translated, $prefixes[$i], $translations[$i]);
            $detected = is_array($detectedLanguages) ? ($detectedLanguages[$i]['language'] ?? null) : null;

            $results[] = new TranslationResult(
                text: $restored,
                sourceText: $text,
                targetLang: strtolower($targetLang),
                detectedSourceLang: is_string($detected) && $detected !== '' ? strtolower($detected) : null,
                provider: self::NAME,
                charCount: mb_strlen($text),
                fromCache: false,
                deterministicTerminology: $translations[$i] !== [] && $complete,
            );
        }

        return $results;
    }

    /**
     * Zielsprachen laut `/languages`; Ergebnis wird für die Lebensdauer der
     * Instanz gemerkt.
     */
    public function getSupportedTargetLanguages(): array {
        if ($this->targetLanguages !== null) {
            return $this->targetLanguages;
        }

        $data = $this->decodeJsonResponse($this->send('GET', '/languages'));

        $codes = [];
        foreach ($data as $language) {
            $code = is_array($language) ? ($language['code'] ?? null) : null;
            if (is_string($code) && $code !== '') {
                $codes[] = strtolower($code);
            }
        }
        sort($codes);

        return $this->targetLanguages = array_values(array_unique($codes));
    }

    /**
     * Token-Anfang, der im Text nicht vorkommt — sonst würde bei der Rückersetzung auch Text des
     * Nutzers zu einem Glossarbegriff.
     */
    private static function unusedPrefix(string $text): string {
        $prefix = self::TOKEN_PREFIX;
        while (stripos($text, $prefix) !== false) {
            $prefix .= 'Q';
        }

        return $prefix;
    }

    /**
     * Glossarbegriffe durch Token ersetzen. Jede Fundstelle bekommt ihre eigene Nummer, damit
     * nach der Übersetzung feststeht, ob alle zurückkamen.
     *
     * @return array{0: string, 1: list<string>} [maskierter Text, Zielübersetzung je Token-Nummer]
     */
    private static function maskTerms(string $text, GlossaryMatcher $matcher, string $prefix, bool $html): array {
        $translations = [];
        $mark = static function (string $found, GlossaryEntry $entry) use (&$translations, $prefix, $html): string {
            $token = $prefix . count($translations) . 'X';
            $translations[] = $html ? GlossaryMatcher::escape($entry->translation) : $entry->translation;

            return $token;
        };
        $masked = $html ? $matcher->replaceInHtml($text, $mark) : $matcher->replaceInText($text, $mark);

        return [$masked, $translations];
    }

    /**
     * Token durch die Zielübersetzungen ersetzen, auch wenn der Dienst sie klein geschrieben oder
     * mit Leerzeichen zerlegt hat.
     *
     * @param list<string> $translations
     * @return array{0: string, 1: bool} [Text, kamen alle Token zurück?]
     */
    private static function restoreTerms(string $text, string $prefix, array $translations): array {
        $missing = $translations;
        $restored = preg_replace_callback("/{$prefix}\\s?(\\d+)\\s?X/iu", static function (array $match) use (&$missing, $translations): string {
            $number = (int) $match[1];
            unset($missing[$number]);

            return $translations[$number] ?? $match[0];
        }, $text);

        return [$restored ?? $text, $restored !== null && $missing === []];
    }
}
