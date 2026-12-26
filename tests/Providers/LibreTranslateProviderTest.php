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

use APIToolkit\API\Transport\RedirectGuard;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\RecordsHttp;
use TranslationToolkit\Entities\{GlossaryEntry, TranslateOptions, TranslationResult};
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

    /**
     * Übersetzt über einen Dienst, der den Text bis auf $change unverändert zurückgibt.
     *
     * @param list<GlossaryEntry> $glossary
     * @param (\Closure(string): string)|null $change
     */
    private function translateEchoed(string $text, array $glossary, ?\Closure $change = null, TextFormat $format = TextFormat::Text): TranslationResult {
        $provider = new LibreTranslateProvider('https://lt.example.test', null, null, $this->respondingClient(function (array $body) use ($change): array {
            $sent = $body['q'][0] ?? null;
            $this->assertIsString($sent);

            return ['translatedText' => [$change === null ? $sent : $change($sent)]];
        }));

        return $provider->translate($text, 'en', 'de', new TranslateOptions(format: $format, glossary: $glossary));
    }

    /** @return iterable<string, array{string, list<GlossaryEntry>, string}> */
    public static function glossaryTexts(): iterable {
        $invoice = new GlossaryEntry('Rechnung', 'invoice');
        yield 'späterer Begriff steckt im Token und im Wort' => ['Die Rechnung zum Termin', [$invoice, new GlossaryEntry('Term', 'deadline')], 'Die invoice zum Termin'];
        yield 'einzelner Buchstabe' => ['Rechnung x', [$invoice, new GlossaryEntry('x', 'mal')], 'invoice mal'];
        yield 'einzelne Ziffer' => ['Rechnung 0 und 10', [$invoice, new GlossaryEntry('0', 'null')], 'invoice null und 10'];
        yield 'Ziffer aus dem Token eines anderen Begriffs' => [
            'Angebot Rechnung und Angebot',
            [new GlossaryEntry('Angebot', 'quote'), $invoice, new GlossaryEntry('1', 'one')],
            'quote invoice und quote',
        ];
        yield 'längster Begriff zuerst' => [
            'Rechnung, Rechnungsnummer, Rechnung Nummer',
            [$invoice, new GlossaryEntry('Rechnungsnummer', 'invoice number'), new GlossaryEntry('Rechnung Nummer', 'invoice no.')],
            'invoice, invoice number, invoice no.',
        ];
        yield 'Übersetzung enthält einen anderen Begriff' => ['Rechnung', [$invoice, new GlossaryEntry('invoice', 'bill')], 'invoice'];
        yield 'Umlaut ist Teil des Wortes' => ['Übermaß Maß', [new GlossaryEntry('Maß', 'measure'), new GlossaryEntry('ber', 'x')], 'Übermaß measure'];
        yield 'Schreibweise der Fundstelle' => ['RECHNUNG', [$invoice], 'invoice'];
        yield 'genaue Schreibweise vor der ungefähren' => ['Arm und arm und ARM', [new GlossaryEntry('Arm', 'arm'), new GlossaryEntry('arm', 'poor')], 'arm und poor und arm'];
        yield 'griechisches Schluss-Sigma' => ['ΛΟΓΟΣ', [new GlossaryEntry('λογος', 'word')], 'word'];
        yield 'Sonderzeichen am Rand' => ['5% auf C++ und .NET', [new GlossaryEntry('%', ' percent'), new GlossaryEntry('C++', 'cpp'), new GlossaryEntry('.NET', 'dotnet')], '5percent auf cpp und dotnet'];
        yield 'Schrift ohne Leerzeichen' => ['請求書を送る', [new GlossaryEntry('請求書', 'invoice')], 'invoiceを送る'];
        yield 'lateinischer Begriff in japanischem Text' => ['ERPシステム', [new GlossaryEntry('ERP', 'erp')], 'erpシステム'];
        yield 'Text enthält ein Token' => ['Code XLTTERM0X, xlttermQ0x und Rechnung', [$invoice], 'Code XLTTERM0X, xlttermQ0x und invoice'];
    }

    /** @param list<GlossaryEntry> $glossary */
    #[DataProvider('glossaryTexts')]
    public function test_glossary_terms_are_replaced_as_whole_words_in_one_pass(string $text, array $glossary, string $expected): void {
        $result = $this->translateEchoed($text, $glossary);

        $this->assertSame($expected, $result->text);
        $this->assertTrue($result->deterministicTerminology);
    }

    public function test_terms_inside_other_words_are_not_forced(): void {
        $result = $this->translateEchoed('Der Artikel', [new GlossaryEntry('Art', 'kind')]);

        $this->assertSame('Der Artikel', $result->text);
        $this->assertFalse($result->deterministicTerminology);
    }

    public function test_a_token_in_other_spelling_still_becomes_the_translation(): void {
        $glossary = [new GlossaryEntry('Rechnung', 'invoice')];

        foreach ([strtolower(...), static fn (string $text): string => str_replace('0', ' 0 ', $text)] as $change) {
            $result = $this->translateEchoed('Die Rechnung', $glossary, $change);
            $this->assertSame('invoice', strstr($result->text, 'invoice'));
            $this->assertTrue($result->deterministicTerminology);
        }
    }

    public function test_a_lost_token_is_reported_as_not_forced(): void {
        $glossary = [new GlossaryEntry('Rechnung', 'invoice'), new GlossaryEntry('Angebot', 'quote')];

        $lost = $this->translateEchoed('Rechnung und Angebot', $glossary, static fn (string $text): string => (string) preg_replace('/ und .*/', ' and', $text));
        $this->assertSame('invoice and', $lost->text);
        $this->assertFalse($lost->deterministicTerminology);

        // Auch ein mehrfach vorkommender Begriff muss an jeder Stelle ankommen
        $once = $this->translateEchoed('Rechnung und Rechnung', $glossary, static fn (string $text): string => (string) preg_replace('/ und .*/', '', $text));
        $this->assertSame('invoice', $once->text);
        $this->assertFalse($once->deterministicTerminology);
    }

    public function test_html_glossary_leaves_tags_alone_and_encodes_translations(): void {
        $result = $this->translateEchoed(
            '<!-- Rechnung --><a href="/rechnung" title="a > Rechnung">Rechnung &amp; R&amp;D</a><style>.rechnung{}</style> &lt;Rechnung&gt;',
            [new GlossaryEntry('Rechnung', 'invoice <b>'), new GlossaryEntry('R&D', 'F&E'), new GlossaryEntry('lt', 'x')],
            format: TextFormat::Html,
        );

        $this->assertSame(
            '<!-- Rechnung --><a href="/rechnung" title="a > Rechnung">invoice &lt;b&gt; &amp; F&amp;E</a><style>.rechnung{}</style> &lt;invoice &lt;b&gt;&gt;',
            $result->text
        );
        $this->assertTrue($result->deterministicTerminology);
    }

    public function test_html_without_a_match_is_sent_as_it_is(): void {
        $html = '<p class=x>Gr&uuml;&szlig;e&nbsp;& mehr <br> 5 < 7';

        $this->assertSame($html, $this->translateEchoed($html, [new GlossaryEntry('Rechnung', 'invoice')], format: TextFormat::Html)->text);
    }

    public function test_a_large_glossary_is_applied(): void {
        $glossary = array_map(static fn (int $i): GlossaryEntry => new GlossaryEntry("Begriff{$i}mitlangemNamen", "term{$i}"), range(1, 5000));

        $this->assertSame('term1 term5000 Begriff5001mitlangemNamen', $this->translateEchoed('Begriff1mitlangemNamen Begriff5000mitlangemNamen Begriff5001mitlangemNamen', $glossary)->text);
    }

    public function test_a_text_may_contain_thousands_of_terms(): void {
        $numbers = range(1, 3000);
        $glossary = array_map(static fn (int $i): GlossaryEntry => new GlossaryEntry("Begriff{$i}", "term{$i}"), $numbers);
        $text = static fn (string $word): string => implode(' ', array_map(static fn (int $i): string => $word . $i, $numbers));

        $result = $this->translateEchoed($text('Begriff'), $glossary);

        $this->assertSame($text('term'), $result->text);
        $this->assertTrue($result->deterministicTerminology);
    }

    public function test_invalid_utf8_with_a_glossary_fails_clearly(): void {
        $this->expectException(TranslationException::class);
        $this->expectExceptionMessage('UTF-8');
        $this->translateEchoed("Rechnung \xFF", [new GlossaryEntry('Rechnung', 'invoice')]);
    }

    public function test_batches_follow_the_limit_of_the_instance(): void {
        $client = $this->mockClient([
            $this->jsonResponse(['translatedText' => ['a', 'b']]),
            $this->jsonResponse(['translatedText' => ['c', 'd']]),
            new Response(500),
        ]);
        $provider = new LibreTranslateProvider('https://lt.example.test', httpClient: $client, maxBatchSize: 2);
        $provider->setRequestInterval(0.0);

        try {
            $provider->translateBatch(['A', 'B', 'C', 'D', 'E'], 'en');
            $this->fail('Erwartet: TranslationException');
        } catch (TranslationException $e) {
            $this->assertSame(['A', 'B', 'C', 'D'], array_column($e->getPartialResults(), 'sourceText'));
            $this->assertSame(['a', 'b', 'c', 'd'], array_column($e->getPartialResults(), 'text'));
        }
        $this->assertSame([['A', 'B'], ['C', 'D'], ['E']], [$this->bodyAt(0)['q'], $this->bodyAt(1)['q'], $this->bodyAt(2)['q']]);
    }

    public function test_the_batch_limit_must_be_positive(): void {
        $this->expectException(TranslationException::class);
        new LibreTranslateProvider(maxBatchSize: 0);
    }

    /** @return iterable<string, array{string}> */
    public static function blockedUrls(): iterable {
        yield 'Metadatendienst' => ['http://169.254.169.254'];
        yield 'Metadatendienst mit TLS' => ['https://169.254.169.254:443/'];
        yield 'Link-Local IPv4' => ['http://169.254.0.7:5000'];
        yield 'Link-Local IPv6' => ['http://[fe80::1]:5000'];
        yield 'Link-Local IPv6 mit Zone' => ['http://[FEBF::1%25eth0]:5000'];
        yield 'IPv4 in IPv6' => ['http://[::ffff:169.254.169.254]'];
        yield 'IPv4 in IPv6, hexadezimal' => ['http://[::ffff:a9fe:a9fe]'];
        yield 'NAT64' => ['https://[64:ff9b::a9fe:a9fe]'];
        yield 'Metadatendienst über IPv6' => ['http://[fd00:ec2::254]'];
        yield 'als Zahl' => ['http://2852039166'];
        yield 'hexadezimal' => ['http://0xa9fea9fe'];
        yield 'oktal' => ['http://0251.0376.0251.0376'];
        yield 'verkürzt' => ['http://169.254.43518'];
        yield 'prozentkodiert' => ['http://%31%36%39.254.169.254'];
        yield 'abschließender Punkt' => ['http://169.254.169.254./'];
        yield 'Name des Metadatendienstes' => ['http://Metadata.Google.Internal'];
    }

    #[DataProvider('blockedUrls')]
    public function test_link_local_and_metadata_addresses_are_refused(string $url): void {
        $client = $this->mockClient([$this->jsonResponse(['translatedText' => ['Hallo']])]);
        $provider = new LibreTranslateProvider($url, 'secret', httpClient: $client, allowInsecureHttp: true);

        try {
            $provider->translate('Hello', 'de');
            $this->fail('Erwartet: TranslationException');
        } catch (TranslationException $e) {
            $this->assertStringContainsString('abgelehnt', $e->getMessage());
        }
        $this->assertCount(0, $this->history);
    }

    /** Provider mit eigenem Client des api-toolkit, nur die Verbindung ist ersetzt. */
    private function providerWithOwnClient(MockHandler $handler): LibreTranslateProvider {
        return new class($handler) extends LibreTranslateProvider {
            public function __construct(private readonly MockHandler $connection) {
                parent::__construct('http://libretranslate:5000', 'secret');
            }

            protected function buildClientConfig(): array {
                return ['handler' => RedirectGuard::stack($this->connection)] + parent::buildClientConfig();
            }
        };
    }

    public function test_a_redirect_does_not_lead_to_a_metadata_address(): void {
        $handler = new MockHandler([new Response(302, ['Location' => 'http://169.254.169.254/latest/meta-data/']), $this->jsonResponse([])]);

        try {
            $this->providerWithOwnClient($handler)->preflight();
            $this->fail('Erwartet: TranslationException');
        } catch (TranslationException $e) {
            $this->assertStringContainsString('Metadatenadresse', $e->getMessage());
        }
        $this->assertCount(1, $handler, 'Die zweite Anfrage darf nicht hinausgehen');
    }

    public function test_texts_and_key_are_not_resent_to_another_host(): void {
        $handler = new MockHandler([new Response(307, ['Location' => 'http://fremd.internal/translate']), $this->jsonResponse(['translatedText' => ['x']])]);

        try {
            $this->providerWithOwnClient($handler)->translate('Hello', 'de');
            $this->fail('Erwartet: TranslationException');
        } catch (TranslationException) {
            $this->assertCount(1, $handler, 'Text und Schlüssel bleiben beim eingetragenen Host');
        }
    }

    public function test_a_redirect_within_the_instance_is_followed(): void {
        $handler = new MockHandler([new Response(308, ['Location' => '/v1/translate']), $this->jsonResponse(['translatedText' => ['Hallo']])]);

        $this->assertSame('Hallo', $this->providerWithOwnClient($handler)->translate('Hello', 'de')->text);
    }
}
