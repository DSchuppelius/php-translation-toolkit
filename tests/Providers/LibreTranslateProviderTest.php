<?php
/*
 * Created on   : Sat Aug 15 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : LibreTranslateProviderTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Providers;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\RecordsHttp;
use TranslationToolkit\Entities\{GlossaryEntry, TranslateOptions};
use TranslationToolkit\Enums\TextFormat;
use TranslationToolkit\Exceptions\TranslationException;
use TranslationToolkit\Providers\LibreTranslateProvider;

final class LibreTranslateProviderTest extends TestCase {
    use RecordsHttp;

    /**
     * @param list<Response> $responses
     */
    private function createProvider(array $responses, ?string $apiKey = null): LibreTranslateProvider {
        return new LibreTranslateProvider('https://lt.example.test', $apiKey, null, $this->mockClient($responses));
    }

    public function test_default_base_url_is_localhost(): void {
        $this->assertSame('http://localhost:5000', (new LibreTranslateProvider)->getBaseUrl());
    }

    public function test_is_available_without_api_key(): void {
        // Öffentliche Instanzen laufen ohne Schlüssel.
        $this->assertTrue((new LibreTranslateProvider)->isAvailable());
    }

    public function test_translate_sends_payload_and_parses_response(): void {
        $provider = $this->createProvider([
            $this->jsonResponse(['translatedText' => ['Hallo Welt'], 'detectedLanguage' => [['language' => 'RU', 'confidence' => 90]]]),
        ]);

        $result = $provider->translate('Привет мир', 'de');

        $request = $this->requestAt(0);
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('/translate', $request->getUri()->getPath());

        $body = $this->bodyAt(0);
        $this->assertSame(['Привет мир'], $body['q']);
        $this->assertSame('auto', $body['source']);
        $this->assertSame('de', $body['target']);
        $this->assertSame('text', $body['format']);
        $this->assertArrayNotHasKey('api_key', $body);

        $this->assertSame('Hallo Welt', $result->text);
        $this->assertSame('ru', $result->detectedSourceLang);
        $this->assertSame('libretranslate', $result->provider);
        $this->assertFalse($result->deterministicTerminology);
    }

    public function test_api_key_and_source_and_html_reach_payload(): void {
        $provider = $this->createProvider([
            $this->jsonResponse(['translatedText' => ['<p>Hallo</p>']]),
        ], apiKey: 'secret');

        $provider->translate('<p>Hello</p>', 'de', 'en', new TranslateOptions(format: TextFormat::Html));

        $body = $this->bodyAt(0);
        $this->assertSame('secret', $body['api_key']);
        $this->assertSame('en', $body['source']);
        $this->assertSame('html', $body['format']);
    }

    public function test_glossary_terms_are_masked_and_restored(): void {
        $provider = $this->createProvider([
            $this->jsonResponse(['translatedText' => ['Das XLTTERM0X ist fällig']]),
        ]);

        $result = $provider->translate('The invoice date is due', 'de', 'en', new TranslateOptions(
            glossary: [new GlossaryEntry('invoice date', 'Belegdatum')]
        ));

        // Der Begriff geht maskiert raus …
        $this->assertSame(['The XLTTERM0X is due'], $this->bodyAt(0)['q']);
        // … und kommt als feste Zielübersetzung zurück.
        $this->assertSame('Das Belegdatum ist fällig', $result->text);
        $this->assertTrue($result->deterministicTerminology);
    }

    public function test_glossary_term_not_present_in_text_is_not_forced(): void {
        $provider = $this->createProvider([
            $this->jsonResponse(['translatedText' => ['Etwas anderes']]),
        ]);

        $result = $provider->translate('Something else', 'de', 'en', new TranslateOptions(
            glossary: [new GlossaryEntry('invoice date', 'Belegdatum')]
        ));

        $this->assertSame(['Something else'], $this->bodyAt(0)['q']);
        $this->assertSame('Etwas anderes', $result->text);
        $this->assertFalse($result->deterministicTerminology);
    }

    public function test_malformed_response_throws(): void {
        $provider = $this->createProvider([$this->jsonResponse(['error' => 'nope'])]);

        $this->expectException(TranslationException::class);
        $this->expectExceptionMessage('translatedText passt nicht zur Anfrage');
        $provider->translate('Text', 'de');
    }

    public function test_rate_limit_is_translated(): void {
        $provider = $this->createProvider([new Response(429)]);
        // Ein einziger Versuch, sonst frisst der Wiederholungspfad die Mock-Antwort.
        $provider->setMaxRetries(1);

        $this->expectException(TranslationException::class);
        $this->expectExceptionMessage('Rate-Limit');
        $provider->translate('Text', 'de');
    }

    public function test_server_error_is_retried_before_failing(): void {
        $provider = $this->createProvider([
            new Response(503),
            $this->jsonResponse(['translatedText' => ['Hallo Welt']]),
        ]);
        $provider->setBaseRetryDelay(0);

        $result = $provider->translate('Hello world', 'de');

        $this->assertSame('Hallo Welt', $result->text);
        $this->assertCount(2, $this->history, 'Der erste Versuch muss wiederholt worden sein');
    }

    public function test_supported_target_languages_are_fetched_once(): void {
        $provider = $this->createProvider([
            $this->jsonResponse([
                ['code' => 'EN', 'name' => 'English', 'targets' => ['de']],
                ['code' => 'de', 'name' => 'German', 'targets' => ['en']],
            ]),
        ]);

        $first = $provider->getSupportedTargetLanguages();
        $second = $provider->getSupportedTargetLanguages();

        $this->assertSame(['de', 'en'], $first);
        $this->assertSame($first, $second);
        $this->assertCount(1, $this->history);
    }

    public function test_preflight_calls_languages(): void {
        $provider = $this->createProvider([$this->jsonResponse([])]);

        $provider->preflight();

        $this->assertSame('/languages', $this->requestAt(0)->getUri()->getPath());
    }
    public function test_translate_batch_sends_all_texts_in_one_request(): void {
        $provider = $this->createProvider([
            $this->jsonResponse(['translatedText' => ['Hallo', 'Welt']]),
        ]);

        $results = $provider->translateBatch(['Hello', 'World'], 'de', 'en');

        $this->assertCount(1, $this->history, 'Beide Texte müssen in einem Request laufen');
        $this->assertSame(['Hello', 'World'], $this->bodyAt(0)['q']);
        $this->assertSame('Hallo', $results[0]->text);
        $this->assertSame('Welt', $results[1]->text);
    }

    /** @return iterable<string, array{string}> */
    public static function insecureRemoteUrls(): iterable {
        yield 'öffentlicher Name' => ['http://lt.example.com:5000'];
        yield 'Großschreibung' => ['HTTP://LT.Example.COM'];
        yield 'abschließender Punkt' => ['http://lt.example.com./'];
        yield 'öffentliche IPv4' => ['http://8.8.8.8:5000'];
        yield 'öffentliche IPv6' => ['http://[2a00:1450:4001:82a::200e]:5000'];
        yield 'localhost nur als Teil des Namens' => ['http://localhost.example.com'];
    }

    /**
     * Texte und Schlüssel gehen nicht im Klartext an einen fremden Host - es darf gar
     * keine Anfrage hinausgehen.
     */
    #[DataProvider('insecureRemoteUrls')]
    public function test_plain_http_to_a_remote_host_is_refused(string $url): void {
        $provider = new LibreTranslateProvider($url, 'secret', null, $this->mockClient([$this->jsonResponse(['translatedText' => ['Hallo']])]));

        try {
            $provider->translate('Hello', 'de');
            $this->fail('Erwartet: TranslationException');
        } catch (TranslationException $e) {
            $this->assertStringContainsString('ohne TLS', $e->getMessage());
            $this->assertStringNotContainsString('secret', $e->getMessage());
        }
        $this->assertCount(0, $this->history);
    }

    /** @return iterable<string, array{string}> */
    public static function acceptedUrls(): iterable {
        yield 'TLS' => ['https://lt.example.com'];
        yield 'localhost' => ['http://localhost:5000'];
        yield 'IPv4-Loopback' => ['http://127.0.0.1:5000'];
        yield 'IPv6-Loopback' => ['http://[::1]:5000'];
        yield 'privates Netz' => ['http://192.168.10.5:5000'];
        yield 'Container' => ['http://libretranslate:5000'];
        yield 'interner Name' => ['http://libre.intern:5000'];
    }

    #[DataProvider('acceptedUrls')]
    public function test_tls_and_own_network_are_accepted(string $url): void {
        $provider = new LibreTranslateProvider($url, 'secret', null, $this->mockClient([$this->jsonResponse(['translatedText' => ['Hallo']])]));

        $this->assertSame('Hallo', $provider->translate('Hello', 'de')->text);
    }

    public function test_plain_http_can_be_allowed_explicitly(): void {
        $client = $this->mockClient([$this->jsonResponse(['translatedText' => ['Hallo']])]);
        $provider = new LibreTranslateProvider('http://lt.example.com', null, null, $client, allowInsecureHttp: true);

        $this->assertSame('Hallo', $provider->translate('Hello', 'de')->text);
    }

    public function test_address_changed_later_is_checked_too(): void {
        $provider = $this->createProvider([$this->jsonResponse([])]);
        $provider->setBaseUrl('http://lt.example.com');

        $this->expectException(TranslationException::class);
        $provider->preflight();
    }
}
