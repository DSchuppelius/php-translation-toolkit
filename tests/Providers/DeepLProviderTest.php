<?php
/*
 * Created on   : Sat Aug 15 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : DeepLProviderTest.php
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
use TranslationToolkit\Enums\{Formality, TextFormat};
use TranslationToolkit\Exceptions\TranslationException;
use TranslationToolkit\Providers\DeepLProvider;
use TranslationToolkit\Stores\InMemoryGlossaryIdStore;

final class DeepLProviderTest extends TestCase {
    use RecordsHttp;

    /**
     * @param list<Response> $responses
     */
    private function createProvider(
        array $responses,
        string $apiKey = 'key',
        ?InMemoryGlossaryIdStore $store = null,
    ): DeepLProvider {
        return new DeepLProvider($apiKey, null, null, $this->mockClient($responses), $store);
    }

    public function test_free_key_selects_free_endpoint(): void {
        $provider = new DeepLProvider('abc123:fx');
        $this->assertSame('https://api-free.deepl.com', $provider->getBaseUrl());
    }

    public function test_pro_key_selects_pro_endpoint(): void {
        $provider = new DeepLProvider('abc123');
        $this->assertSame('https://api.deepl.com', $provider->getBaseUrl());
    }

    public function test_explicit_base_url_wins(): void {
        $provider = new DeepLProvider('abc123:fx', 'https://proxy.example.test/');
        $this->assertSame('https://proxy.example.test', $provider->getBaseUrl());
    }

    public function test_is_available_requires_api_key(): void {
        $this->assertFalse((new DeepLProvider(''))->isAvailable());
        $this->assertTrue((new DeepLProvider('key'))->isAvailable());
    }

    public function test_translate_without_key_throws(): void {
        $this->expectException(TranslationException::class);
        (new DeepLProvider(''))->translate('Text', 'de');
    }

    public function test_translate_parses_response_and_sends_auth_header(): void {
        $provider = $this->createProvider([
            $this->jsonResponse(['translations' => [['detected_source_language' => 'RU', 'text' => 'Hallo Welt']]]),
        ]);

        $result = $provider->translate('Привет мир', 'de');

        $this->assertCount(1, $this->history);
        $request = $this->requestAt(0);
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('/v2/translate', $request->getUri()->getPath());
        $this->assertSame('DeepL-Auth-Key key', $request->getHeaderLine('Authorization'));

        $body = $this->bodyAt(0);
        $this->assertSame(['Привет мир'], $body['text']);
        $this->assertSame('DE', $body['target_lang']);
        $this->assertArrayNotHasKey('source_lang', $body);
        $this->assertArrayNotHasKey('tag_handling', $body);
        $this->assertArrayNotHasKey('formality', $body);
        $this->assertArrayNotHasKey('glossary_id', $body);

        $this->assertSame('Hallo Welt', $result->text);
        $this->assertSame('ru', $result->detectedSourceLang);
        $this->assertSame('de', $result->targetLang);
        $this->assertSame('deepl', $result->provider);
        $this->assertSame(mb_strlen('Привет мир'), $result->charCount);
        $this->assertFalse($result->fromCache);
        $this->assertFalse($result->deterministicTerminology);
    }

    public function test_translate_passes_source_lang(): void {
        $provider = $this->createProvider([
            $this->jsonResponse(['translations' => [['text' => 'Hello']]]),
        ]);

        $provider->translate('Hallo', 'en', 'de');

        $this->assertSame('DE', $this->bodyAt(0)['source_lang']);
    }

    public function test_html_and_formality_options_reach_payload(): void {
        $provider = $this->createProvider([
            $this->jsonResponse(['translations' => [['text' => '<p>Hello</p>']]]),
        ]);

        $provider->translate('<p>Hallo</p>', 'en', 'de', new TranslateOptions(
            format: TextFormat::Html,
            formality: Formality::More,
        ));

        $body = $this->bodyAt(0);
        $this->assertSame('html', $body['tag_handling']);
        $this->assertSame('prefer_more', $body['formality']);
    }

    public function test_glossary_is_created_and_id_reused(): void {
        $store = new InMemoryGlossaryIdStore;
        $provider = $this->createProvider([
            $this->jsonResponse(['glossary_id' => 'gl-1']),
            $this->jsonResponse(['translations' => [['text' => 'Belegdatum']]]),
        ], store: $store);

        $options = new TranslateOptions(glossary: [new GlossaryEntry('invoice date', 'Belegdatum')]);
        $result = $provider->translate('invoice date', 'de', 'en', $options);

        // 1. Request: Glossar-Anlage
        $create = $this->requestAt(0);
        $this->assertSame('POST', $create->getMethod());
        $this->assertSame('/v3/glossaries', $create->getUri()->getPath());
        $dictionary = $this->bodyAt(0)['dictionaries'][0];
        $this->assertSame('EN', $dictionary['source_lang']);
        $this->assertSame('DE', $dictionary['target_lang']);
        $this->assertSame("invoice date\tBelegdatum", $dictionary['entries']);
        $this->assertSame('tsv', $dictionary['entries_format']);

        // 2. Request: Übersetzung mit Glossar-ID
        $this->assertSame('/v2/translate', $this->requestAt(1)->getUri()->getPath());
        $this->assertSame('gl-1', $this->bodyAt(1)['glossary_id']);

        $this->assertTrue($result->deterministicTerminology);
        $this->assertSame('gl-1', $store->get());
    }

    public function test_known_glossary_is_updated_in_place(): void {
        $store = new InMemoryGlossaryIdStore;
        $store->set('gl-existing');
        $provider = $this->createProvider([
            $this->jsonResponse([]),
            $this->jsonResponse(['translations' => [['text' => 'Belegdatum']]]),
        ], store: $store);

        $provider->translate('invoice date', 'de', 'en', new TranslateOptions(
            glossary: [new GlossaryEntry('invoice date', 'Belegdatum')]
        ));

        $update = $this->requestAt(0);
        $this->assertSame('PUT', $update->getMethod());
        $this->assertSame('/v3/glossaries/gl-existing/dictionaries', $update->getUri()->getPath());
        $this->assertSame('gl-existing', $store->get());
    }

    public function test_vanished_glossary_is_recreated(): void {
        $store = new InMemoryGlossaryIdStore;
        $store->set('gl-gone');
        $provider = $this->createProvider([
            new Response(404),
            $this->jsonResponse(['glossary_id' => 'gl-new']),
            $this->jsonResponse(['translations' => [['text' => 'Belegdatum']]]),
        ], store: $store);

        $result = $provider->translate('invoice date', 'de', 'en', new TranslateOptions(
            glossary: [new GlossaryEntry('invoice date', 'Belegdatum')]
        ));

        $this->assertSame('PUT', $this->requestAt(0)->getMethod());
        $this->assertSame('/v3/glossaries', $this->requestAt(1)->getUri()->getPath());
        $this->assertSame('gl-new', $this->bodyAt(2)['glossary_id']);
        $this->assertSame('gl-new', $store->get());
        $this->assertTrue($result->deterministicTerminology);
    }

    public function test_glossary_without_source_lang_is_skipped(): void {
        $provider = $this->createProvider([
            $this->jsonResponse(['translations' => [['text' => 'Belegdatum']]]),
        ]);

        $result = $provider->translate('invoice date', 'de', null, new TranslateOptions(
            glossary: [new GlossaryEntry('invoice date', 'Belegdatum')]
        ));

        // DeepL-Glossare brauchen ein Sprachpaar: kein Sync, keine Erzwingung.
        $this->assertCount(1, $this->history);
        $this->assertSame('/v2/translate', $this->requestAt(0)->getUri()->getPath());
        $this->assertArrayNotHasKey('glossary_id', $this->bodyAt(0));
        $this->assertFalse($result->deterministicTerminology);
    }

    public function test_glossary_entries_without_translation_are_ignored(): void {
        $provider = $this->createProvider([
            $this->jsonResponse(['translations' => [['text' => 'Text']]]),
        ]);

        $result = $provider->translate('Text', 'de', 'en', new TranslateOptions(
            glossary: [new GlossaryEntry('term', '  ')]
        ));

        $this->assertCount(1, $this->history);
        $this->assertFalse($result->deterministicTerminology);
    }

    public function test_translate_with_malformed_response_throws(): void {
        $provider = $this->createProvider([
            $this->jsonResponse(['translations' => []]),
        ]);

        $this->expectException(TranslationException::class);
        $this->expectExceptionMessage('Anzahl der Übersetzungen passt nicht zur Anfrage');
        $provider->translate('Text', 'de');
    }

    public function test_auth_error_is_translated(): void {
        $provider = $this->createProvider([new Response(403)]);

        $this->expectException(TranslationException::class);
        $this->expectExceptionMessage('HTTP 403');
        $provider->translate('Text', 'de');
    }

    public function test_quota_exceeded_is_translated(): void {
        $provider = $this->createProvider([new Response(456)]);

        $this->expectException(TranslationException::class);
        $this->expectExceptionMessage('Zeichenkontingent');
        $provider->translate('Text', 'de');
    }

    public function test_get_usage_maps_response(): void {
        $provider = $this->createProvider([
            $this->jsonResponse(['character_count' => 12450, 'character_limit' => 500000]),
        ]);

        $usage = $provider->getUsage();

        $request = $this->requestAt(0);
        $this->assertSame('GET', $request->getMethod());
        $this->assertSame('/v2/usage', $request->getUri()->getPath());
        $this->assertSame(12450, $usage['characterCount']);
        $this->assertSame(500000, $usage['characterLimit']);
    }

    public function test_preflight_calls_usage(): void {
        $provider = $this->createProvider([
            $this->jsonResponse(['character_count' => 0, 'character_limit' => 500000]),
        ]);

        $provider->preflight();

        $this->assertSame('/v2/usage', $this->requestAt(0)->getUri()->getPath());
    }
    public function test_translate_batch_bundles_texts_in_one_request(): void {
        $provider = $this->createProvider([
            $this->jsonResponse(['translations' => [['text' => 'Hallo'], ['text' => 'Welt']]]),
        ]);

        $results = $provider->translateBatch(['Hello', 'World'], 'de');

        $this->assertCount(1, $this->history, 'Beide Texte müssen in einem Request laufen');
        $this->assertSame(['Hello', 'World'], $this->bodyAt(0)['text']);
        $this->assertSame('Hallo', $results[0]->text);
        $this->assertSame('Welt', $results[1]->text);
        $this->assertSame('Hello', $results[0]->sourceText);
    }

    public function test_translate_batch_chunks_above_api_limit(): void {
        $texts = array_map(static fn (int $i): string => "Text {$i}", range(1, 51));
        $firstChunk = array_map(static fn (int $i): array => ['text' => "Übersetzt {$i}"], range(1, 50));
        $provider = $this->createProvider([
            $this->jsonResponse(['translations' => $firstChunk]),
            $this->jsonResponse(['translations' => [['text' => 'Übersetzt 51']]]),
        ]);

        $results = $provider->translateBatch($texts, 'de');

        $this->assertCount(2, $this->history, '51 Texte müssen auf zwei Requests verteilt werden');
        $this->assertCount(50, $this->bodyAt(0)['text']);
        $this->assertCount(1, $this->bodyAt(1)['text']);
        $this->assertCount(51, $results);
        $this->assertSame('Übersetzt 51', $results[50]->text);
    }

    public function test_unchanged_glossary_is_synced_only_once(): void {
        $store = new InMemoryGlossaryIdStore;
        $provider = $this->createProvider([
            $this->jsonResponse(['glossary_id' => 'gl-1']),
            $this->jsonResponse(['translations' => [['text' => 'Belegdatum']]]),
            $this->jsonResponse(['translations' => [['text' => 'Belegdatum']]]),
        ], store: $store);

        $options = new TranslateOptions(glossary: [new GlossaryEntry('invoice date', 'Belegdatum')]);
        $provider->translate('invoice date', 'de', 'en', $options);
        $provider->translate('invoice date is due', 'de', 'en', $options);

        // Anlage + 2x Übersetzung — KEIN zweiter Glossar-Sync
        $this->assertCount(3, $this->history);
        $this->assertSame('/v3/glossaries', $this->requestAt(0)->getUri()->getPath());
        $this->assertSame('/v2/translate', $this->requestAt(1)->getUri()->getPath());
        $this->assertSame('/v2/translate', $this->requestAt(2)->getUri()->getPath());
    }

    public function test_changed_glossary_triggers_resync(): void {
        $store = new InMemoryGlossaryIdStore;
        $provider = $this->createProvider([
            $this->jsonResponse(['glossary_id' => 'gl-1']),
            $this->jsonResponse(['translations' => [['text' => 'Belegdatum']]]),
            $this->jsonResponse([]),
            $this->jsonResponse(['translations' => [['text' => 'Rechnungsdatum']]]),
        ], store: $store);

        $provider->translate('invoice date', 'de', 'en', new TranslateOptions(
            glossary: [new GlossaryEntry('invoice date', 'Belegdatum')]
        ));
        $provider->translate('invoice date', 'de', 'en', new TranslateOptions(
            glossary: [new GlossaryEntry('invoice date', 'Rechnungsdatum')]
        ));

        // Geänderte Einträge -> PUT auf das bestehende Glossar vor der zweiten Übersetzung
        $this->assertCount(4, $this->history);
        $this->assertSame('PUT', $this->requestAt(2)->getMethod());
        $this->assertSame('/v3/glossaries/gl-1/dictionaries', $this->requestAt(2)->getUri()->getPath());
    }

    public function test_unsupported_target_language_fails_without_request(): void {
        $provider = $this->createProvider([]);

        $this->expectException(TranslationException::class);
        $this->expectExceptionMessage('Zielsprache "xx"');
        $provider->translate('Text', 'xx');
    }

    private function invoiceGlossary(): TranslateOptions {
        return new TranslateOptions(glossary: [new GlossaryEntry('Rechnung', 'invoice')]);
    }

    /** @return list<string> Methode und Pfad der aufgezeichneten Requests */
    private function calls(): array {
        $calls = [];
        for ($i = 0; $i < count($this->history); $i++) {
            $calls[] = $this->requestAt($i)->getMethod() . ' ' . $this->requestAt($i)->getUri()->getPath();
        }

        return $calls;
    }

    /** @return iterable<string, array{int}> */
    public static function temporaryOrForeignErrors(): iterable {
        foreach ([400, 401, 403, 429, 456, 500, 503] as $status) {
            yield "HTTP {$status}" => [$status];
        }
    }

    #[DataProvider('temporaryOrForeignErrors')]
    public function test_a_failed_update_does_not_create_another_glossary(int $status): void {
        $store = new InMemoryGlossaryIdStore;
        $store->set('gl-existing');
        $store->setSyncedFingerprint('older');
        $provider = $this->createProvider([new Response($status)], store: $store);
        $provider->setMaxRetries(1);

        try {
            $provider->translate('Rechnung', 'en', 'de', $this->invoiceGlossary());
            $this->fail('Erwartet: TranslationException');
        } catch (TranslationException $e) {
            $this->assertSame($status, $e->getCode());
        }

        $this->assertSame(['PUT /v3/glossaries/gl-existing/dictionaries'], $this->calls());
        $this->assertSame('gl-existing', $store->get());
        $this->assertSame('older', $store->getSyncedFingerprint());
    }

    /** Glossar bei DeepL gelöscht oder Schlüssel eines anderen Kontos: Der Fingerprint stimmt noch, die ID nicht mehr. */
    public function test_a_glossary_missing_at_translation_is_recreated_once(): void {
        $store = new InMemoryGlossaryIdStore;
        $provider = $this->createProvider([
            $this->jsonResponse(['glossary_id' => 'gl-1']),
            $this->jsonResponse(['translations' => [['text' => 'invoice']]]),
            new Response(404),
            new Response(404),
            $this->jsonResponse(['glossary_id' => 'gl-2']),
            $this->jsonResponse(['translations' => [['text' => 'invoice']]]),
            $this->jsonResponse(['translations' => [['text' => 'invoice']]]),
        ], store: $store);

        $provider->translate('Rechnung', 'en', 'de', $this->invoiceGlossary());
        $result = $provider->translate('Rechnung', 'en', 'de', $this->invoiceGlossary());
        $provider->translate('Rechnung', 'en', 'de', $this->invoiceGlossary());

        $this->assertSame('invoice', $result->text);
        $this->assertTrue($result->deterministicTerminology);
        $this->assertSame('gl-2', $store->get());
        $this->assertSame([
            'POST /v3/glossaries',
            'POST /v2/translate',
            'POST /v2/translate',
            'PUT /v3/glossaries/gl-1/dictionaries',
            'POST /v3/glossaries',
            'POST /v2/translate',
            'POST /v2/translate',
        ], $this->calls());
        $this->assertSame('gl-2', $this->bodyAt(5)['glossary_id']);
    }

    /** Ein 404 aus anderem Grund (falsche Basis-URL) legt kein Glossar an und läuft nicht im Kreis. */
    public function test_a_lasting_not_found_is_reported_after_one_retry(): void {
        $store = new InMemoryGlossaryIdStore;
        $provider = $this->createProvider([
            $this->jsonResponse(['glossary_id' => 'gl-1']),
            new Response(404),
            $this->jsonResponse([]),
            new Response(404),
        ], store: $store);

        try {
            $provider->translate('Rechnung', 'en', 'de', $this->invoiceGlossary());
            $this->fail('Erwartet: TranslationException');
        } catch (TranslationException $e) {
            $this->assertSame(404, $e->getCode());
        }

        $this->assertSame(['POST /v3/glossaries', 'POST /v2/translate', 'PUT /v3/glossaries/gl-1/dictionaries', 'POST /v2/translate'], $this->calls());
        $this->assertSame('gl-1', $store->get());
    }

    public function test_not_found_without_a_glossary_is_not_retried(): void {
        $provider = $this->createProvider([new Response(404)]);

        try {
            $provider->translate('Rechnung', 'en', 'de');
            $this->fail('Erwartet: TranslationException');
        } catch (TranslationException $e) {
            $this->assertSame(404, $e->getCode());
        }
        $this->assertCount(1, $this->history);
    }

    public function test_later_chunks_use_the_recreated_glossary(): void {
        $store = new InMemoryGlossaryIdStore;
        $translations = static fn (int $count): array => ['translations' => array_fill(0, $count, ['text' => 'x'])];
        $provider = $this->createProvider([
            $this->jsonResponse(['glossary_id' => 'gl-1']),
            $this->jsonResponse($translations(1)),
            new Response(404),
            new Response(404),
            $this->jsonResponse(['glossary_id' => 'gl-2']),
            $this->jsonResponse($translations(50)),
            $this->jsonResponse($translations(1)),
        ], store: $store);

        $provider->translate('Rechnung', 'en', 'de', $this->invoiceGlossary());
        $results = $provider->translateBatch(array_fill(0, 51, 'Rechnung'), 'en', 'de', $this->invoiceGlossary());

        $this->assertCount(51, $results);
        $this->assertSame('gl-2', $this->bodyAt(6)['glossary_id']);
    }

    /** DeepL lehnt doppelte Quellbegriffe, Steuerzeichen und Leerraum am Rand ab. */
    public function test_glossary_lines_are_clean_and_unique(): void {
        $provider = $this->createProvider([
            $this->jsonResponse(['glossary_id' => 'gl-1']),
            $this->jsonResponse(['translations' => [['text' => 'x']]]),
        ]);

        $provider->translate('Text', 'en', 'de', new TranslateOptions(glossary: [
            new GlossaryEntry('Rechnung', 'invoice'),
            new GlossaryEntry('Rechnung ', 'bill'),
            new GlossaryEntry("offene\tRechnung", "open\r\ninvoice\u{2028}"),
            new GlossaryEntry('offene Rechnung', 'unpaid'),
            new GlossaryEntry('Arm', 'arm'),
            new GlossaryEntry('arm', 'poor'),
            new GlossaryEntry('', 'leer'),
        ]));

        $this->assertSame("Rechnung\tinvoice\noffene Rechnung\topen invoice\nArm\tarm\narm\tpoor", $this->bodyAt(0)['dictionaries'][0]['entries']);
    }

    public function test_translate_batch_respects_the_request_size(): void {
        // Kyrillisch belegt im JSON sechs Byte je Zeichen, 128 KiB sind also mit 22 000 Zeichen voll
        $texts = array_map(static fn (int $i): string => str_repeat('ж', 5000) . $i, range(1, 10));
        $echo = $this->deepLEcho();
        $provider = new DeepLProvider('key', httpClient: $this->mockClient([$echo, $echo, $echo]));
        $provider->setRequestInterval(0.0);

        $results = $provider->translateBatch($texts, 'de');

        $this->assertSame($texts, array_column($results, 'text'));
        $this->assertCount(3, $this->history);
        foreach ([0, 1, 2] as $i) {
            $this->assertLessThan(128 * 1024, strlen((string) $this->requestAt($i)->getBody()));
        }
    }

    public function test_a_text_above_the_request_size_is_left_to_deepl(): void {
        $provider = $this->createProvider([$this->jsonResponse(['translations' => [['text' => 'a']]]), new Response(413)]);

        try {
            $provider->translateBatch(['kurz', str_repeat('x', 130 * 1024), 'auch kurz'], 'en');
            $this->fail('Erwartet: TranslationException');
        } catch (TranslationException $e) {
            $this->assertSame(413, $e->getCode());
            $this->assertSame(['kurz'], array_column($e->getPartialResults(), 'sourceText'));
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function regionalLanguages(): iterable {
        yield 'britisches Englisch' => ['en-gb', 'EN-GB'];
        yield 'Großschreibung' => ['EN-US', 'EN-US'];
        yield 'brasilianisches Portugiesisch' => ['pt-br', 'PT-BR'];
        yield 'europäisches Portugiesisch' => ['pt-pt', 'PT-PT'];
        yield 'vereinfachtes Chinesisch' => ['zh-hans', 'ZH-HANS'];
        yield 'traditionelles Chinesisch' => ['zh-Hant', 'ZH-HANT'];
    }

    #[DataProvider('regionalLanguages')]
    public function test_regional_target_languages_are_passed_on(string $language, string $sent): void {
        $provider = $this->createProvider([$this->jsonResponse(['translations' => [['text' => 'x']]])]);

        $result = $provider->translate('Text', $language);

        $this->assertSame($sent, $this->bodyAt(0)['target_lang']);
        $this->assertSame(strtolower($language), $result->targetLang);
        $this->assertContains(strtolower($language), $provider->getSupportedTargetLanguages());
    }

    public function test_a_glossary_covers_all_variants_of_a_language(): void {
        $translation = fn (): Response => $this->jsonResponse(['translations' => [['text' => 'invoice']]]);
        $provider = new DeepLProvider('key', httpClient: $this->mockClient([$this->jsonResponse(['glossary_id' => 'gl-1']), $translation, $translation]));
        $options = new TranslateOptions(glossary: [new GlossaryEntry('Rechnung', 'invoice')]);

        $provider->translate('Rechnung', 'en-gb', 'de', $options);
        $provider->translate('Rechnung', 'en', 'de', $options);

        $this->assertSame('EN', $this->bodyAt(0)['dictionaries'][0]['target_lang'], 'DeepL erlaubt EN und EN-GB nicht nebeneinander');
        $this->assertSame(['EN-GB', 'gl-1'], [$this->bodyAt(1)['target_lang'], $this->bodyAt(1)['glossary_id']]);
        $this->assertCount(3, $this->history, 'Der Wechsel der Variante gleicht das Glossar nicht neu ab');
    }
}
