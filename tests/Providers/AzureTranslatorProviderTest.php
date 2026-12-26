<?php
/*
 * Created on   : Sat Aug 15 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : AzureTranslatorProviderTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Providers;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Tests\Support\RecordsHttp;
use TranslationToolkit\Entities\{GlossaryEntry, TranslateOptions, TranslationResult};
use TranslationToolkit\Enums\TextFormat;
use TranslationToolkit\Exceptions\TranslationException;
use TranslationToolkit\Providers\AzureTranslatorProvider;

final class AzureTranslatorProviderTest extends TestCase {
    use RecordsHttp;

    /**
     * @param list<Response> $responses
     */
    private function createProvider(array $responses, string $apiKey = 'key', ?string $region = null): AzureTranslatorProvider {
        return new AzureTranslatorProvider($apiKey, $region, null, null, $this->mockClient($responses));
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function translationResponse(string $text = 'Hallo Welt', array $extra = []): Response {
        return $this->jsonResponse([array_merge(
            ['detectedLanguage' => ['language' => 'ru', 'score' => 1.0], 'translations' => [['text' => $text, 'to' => 'de']]],
            $extra
        )]);
    }

    /**
     * Query-Parameter des aufgezeichneten Requests.
     *
     * @return array<array-key, array<mixed>|string>
     */
    private function queryAt(int $index): array {
        parse_str($this->requestAt($index)->getUri()->getQuery(), $query);

        return $query;
    }

    public function test_is_available_requires_api_key(): void {
        $this->assertFalse((new AzureTranslatorProvider(''))->isAvailable());
        $this->assertTrue((new AzureTranslatorProvider('key'))->isAvailable());
    }

    public function test_translate_without_key_throws(): void {
        $this->expectException(TranslationException::class);
        (new AzureTranslatorProvider(''))->translate('Text', 'de');
    }

    public function test_translate_sends_key_and_parses_response(): void {
        $provider = $this->createProvider([$this->translationResponse()]);

        $result = $provider->translate('Привет мир', 'de');

        $request = $this->requestAt(0);
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('/translate', $request->getUri()->getPath());
        $this->assertSame('key', $request->getHeaderLine('Ocp-Apim-Subscription-Key'));
        $this->assertSame('', $request->getHeaderLine('Ocp-Apim-Subscription-Region'));

        $query = $this->queryAt(0);
        $this->assertSame('3.0', $query['api-version']);
        $this->assertSame('de', $query['to']);
        $this->assertArrayNotHasKey('from', $query);
        $this->assertArrayNotHasKey('textType', $query);

        $this->assertSame([['Text' => 'Привет мир']], $this->bodyAt(0));

        $this->assertSame('Hallo Welt', $result->text);
        $this->assertSame('ru', $result->detectedSourceLang);
        $this->assertSame('azure_translator', $result->provider);
        $this->assertSame(mb_strlen('Привет мир'), $result->charCount);
        $this->assertFalse($result->deterministicTerminology);
    }

    public function test_region_header_is_sent_when_configured(): void {
        $provider = $this->createProvider([$this->translationResponse()], region: 'westeurope');

        $provider->translate('Text', 'de');

        $this->assertSame('westeurope', $this->requestAt(0)->getHeaderLine('Ocp-Apim-Subscription-Region'));
    }

    public function test_source_lang_and_html_reach_query(): void {
        $provider = $this->createProvider([$this->translationResponse('<p>Hallo</p>')]);

        $provider->translate('<p>Hello</p>', 'de', 'en', new TranslateOptions(format: TextFormat::Html));

        $query = $this->queryAt(0);
        $this->assertSame('en', $query['from']);
        $this->assertSame('html', $query['textType']);
    }

    public function test_glossary_becomes_dynamic_dictionary_markup(): void {
        $provider = $this->createProvider([$this->translationResponse('Das Belegdatum')]);

        $result = $provider->translate('The invoice date', 'de', 'en', new TranslateOptions(
            glossary: [new GlossaryEntry('invoice date', 'Belegdatum')]
        ));

        $sent = $this->bodyAt(0)[0]['Text'];
        $this->assertSame(
            'The <mstrans:dictionary translation="Belegdatum">invoice date</mstrans:dictionary>',
            $sent
        );
        // Dictionary-Markup verlangt HTML-Modus.
        $this->assertSame('html', $this->queryAt(0)['textType']);
        $this->assertTrue($result->deterministicTerminology);
    }

    public function test_glossary_translation_is_attribute_escaped(): void {
        $provider = $this->createProvider([$this->translationResponse()]);

        $provider->translate('term', 'de', 'en', new TranslateOptions(
            glossary: [new GlossaryEntry('term', 'A "B" & C')]
        ));

        $this->assertStringContainsString('translation="A &quot;B&quot; &amp; C"', $this->bodyAt(0)[0]['Text']);
    }

    public function test_malformed_response_throws(): void {
        $provider = $this->createProvider([$this->jsonResponse([['translations' => []]])]);

        $this->expectException(TranslationException::class);
        $this->expectExceptionMessage('translations[0].text fehlt');
        $provider->translate('Text', 'de');
    }

    public function test_auth_error_is_translated(): void {
        $provider = $this->createProvider([new Response(401)]);

        $this->expectException(TranslationException::class);
        $this->expectExceptionMessage('Authentifizierung');
        $provider->translate('Text', 'de');
    }

    public function test_supported_target_languages_are_fetched_once(): void {
        $provider = $this->createProvider([
            $this->jsonResponse(['translation' => ['DE' => ['name' => 'German'], 'en' => ['name' => 'English']]]),
        ]);

        $first = $provider->getSupportedTargetLanguages();
        $second = $provider->getSupportedTargetLanguages();

        $this->assertSame(['de', 'en'], $first);
        $this->assertSame($first, $second);
        $this->assertCount(1, $this->history, 'Sprachliste darf nur einmal geholt werden');
        $this->assertSame('/languages', $this->requestAt(0)->getUri()->getPath());
    }
    public function test_translate_batch_bundles_texts_in_one_request(): void {
        $provider = $this->createProvider([
            $this->jsonResponse([
                ['translations' => [['text' => 'Hallo']]],
                ['translations' => [['text' => 'Welt']]],
            ]),
        ]);

        $results = $provider->translateBatch(['Hello', 'World'], 'de', 'en');

        $this->assertCount(1, $this->history, 'Beide Texte müssen in einem Request laufen');
        $body = $this->bodyAt(0);
        $this->assertSame('Hello', $body[0]['Text']);
        $this->assertSame('World', $body[1]['Text']);
        $this->assertSame('Hallo', $results[0]->text);
        $this->assertSame('Welt', $results[1]->text);
    }

    /**
     * Übersetzt über einen Dienst, der den gesendeten Text zurückgibt: Dictionary-Markup durch die
     * Zielübersetzung ersetzt, übriges Markup unverändert.
     *
     * @param list<GlossaryEntry> $glossary
     * @param (\Closure(string): string)|null $change
     */
    private function translateEchoed(string $text, array $glossary, ?\Closure $change = null, TextFormat $format = TextFormat::Text): TranslationResult {
        $provider = new AzureTranslatorProvider('key', null, null, null, $this->respondingClient(function (array $body) use ($change): array {
            $sent = $body[0]['Text'] ?? null;
            $this->assertIsString($sent);
            $translated = (string) preg_replace('~<mstrans:dictionary translation="([^"]*)">[^<]*</mstrans:dictionary>~', '$1', $sent);
            $this->assertStringNotContainsString('mstrans', $translated, 'Das Markup muss wohlgeformt sein');

            return [['translations' => [['text' => $change === null ? $translated : $change($translated)]]]];
        }));

        return $provider->translate($text, 'en', 'de', new TranslateOptions(format: $format, glossary: $glossary));
    }

    /** @return iterable<string, array{string, list<GlossaryEntry>, string}> */
    public static function markedTexts(): iterable {
        $mark = static fn (string $found, string $translation): string => sprintf('<mstrans:dictionary translation="%s">%s</mstrans:dictionary>', $translation, $found);
        $invoice = new GlossaryEntry('Rechnung', 'invoice');
        yield 'Begriff steckt in einer Übersetzung' => ['Die Rechnung ist da', [$invoice, new GlossaryEntry('voice', 'Stimme')], 'Die ' . $mark('Rechnung', 'invoice') . ' ist da'];
        yield 'Begriff steckt im Markup' => ['Rechnung', [$invoice, new GlossaryEntry('translation', 'x'), new GlossaryEntry('dictionary', 'y')], $mark('Rechnung', 'invoice')];
        yield 'doppelter Begriff' => ['Rechnung', [$invoice, new GlossaryEntry('Rechnung', 'bill')], $mark('Rechnung', 'invoice')];
        yield 'Teilwort und längster Begriff' => [
            'Artikel mit Rechnungsnummer',
            [new GlossaryEntry('Art', 'kind'), $invoice, new GlossaryEntry('Rechnungsnummer', 'invoice number')],
            'Artikel mit ' . $mark('Rechnungsnummer', 'invoice number'),
        ];
        yield 'Klartext mit Sonderzeichen' => ['Menge < 5 & Preis > 3 Rechnung', [$invoice], 'Menge &lt; 5 &amp; Preis &gt; 3 ' . $mark('Rechnung', 'invoice')];
        yield 'Begriff mit Sonderzeichen' => ['R&D "neu"', [new GlossaryEntry('R&D', 'F&E "x"')], $mark('R&amp;D', 'F&amp;E &quot;x&quot;') . ' "neu"'];
        yield 'Dollarzeichen und Rückbezüge' => [
            'Liste ab US$5',
            [new GlossaryEntry('US$5', 'five $ dollars'), new GlossaryEntry('Liste', 'list $1 \\0')],
            $mark('Liste', 'list $1 \\0') . ' ab ' . $mark('US$5', 'five $ dollars'),
        ];
        yield 'eingeschleustes Markup' => [
            '<mstrans:dictionary translation="x">y</mstrans:dictionary>',
            [$invoice],
            '&lt;mstrans:dictionary translation="x"&gt;y&lt;/mstrans:dictionary&gt;',
        ];
    }

    /** @param list<GlossaryEntry> $glossary */
    #[DataProvider('markedTexts')]
    public function test_plain_text_is_sent_as_valid_markup(string $text, array $glossary, string $expected): void {
        $provider = $this->createProvider([$this->translationResponse()]);

        $provider->translate($text, 'en', 'de', new TranslateOptions(glossary: $glossary));

        $this->assertSame($expected, $this->bodyAt(0)[0]['Text']);
    }

    /** @return iterable<string, array{string}> */
    public static function plainTexts(): iterable {
        yield 'Sonderzeichen' => ['Montage & Inbetriebnahme < 5 > 3 "x" \'y\' {t}'];
        yield 'Entities und Tags im Klartext' => ['&amp; &lt;br&gt; <br> <b>{t}</b> &nbsp;'];
        yield 'Zeilenumbrüche' => ["Zeile {t}\nzweite\r\n\r\n  - dritte {t}\n"];
        yield 'Tabulatoren und Leerzeichen' => ["  Pos.\t1   {t}  neu \t "];
        yield 'geschützte Leerzeichen' => ["5\u{00A0}€  {t}"];
        yield 'nur Leerraum' => [" \n "];
    }

    #[DataProvider('plainTexts')]
    public function test_plain_text_comes_back_with_characters_and_whitespace(string $text): void {
        $glossary = [new GlossaryEntry('Rechnung', 'invoice & <co>')];
        $keepNbsp = str_contains($text, "\u{00A0}") ? static fn (string $t): string => str_replace("\u{00A0}", ' ', $t) : static fn (string $t): string => $t;

        $result = $this->translateEchoed(str_replace('{t}', 'Rechnung', $text), $glossary);

        $this->assertSame($keepNbsp(str_replace('{t}', 'invoice & <co>', $text)), $keepNbsp($result->text));
        $this->assertSame(str_replace('{t}', 'Rechnung', $text), $result->sourceText);
    }

    public function test_plain_text_answer_may_spell_markup_differently(): void {
        $change = static fn (string $html): string => str_replace(['<br/>', "'"], [' <BR> ', '&#39;'], $html) . '&nbsp;&quot;';

        $this->assertSame("Peter's\ninvoice\u{00A0}\"", $this->translateEchoed("Peter's\nRechnung", [new GlossaryEntry('Rechnung', 'invoice')], $change)->text);
    }

    public function test_plain_text_keeps_its_lines_when_the_answer_has_other_breaks(): void {
        $change = static fn (string $html): string => str_replace('<br/>', '<br/><br/>', $html);

        $this->assertSame("a\n\ninvoice", $this->translateEchoed("a\r\nRechnung", [new GlossaryEntry('Rechnung', 'invoice')], $change)->text);
    }

    public function test_plain_text_without_a_glossary_is_sent_and_returned_as_it_is(): void {
        $text = "Menge < 5 &amp; \n Preis";

        $this->assertSame($text, $this->translateEchoed($text, [])->text);
        $this->assertSame($text, $this->bodyAt(0)[0]['Text']);
        $this->assertArrayNotHasKey('textType', $this->queryAt(0));
    }

    public function test_html_glossary_leaves_tags_alone(): void {
        $html = '<a href="/rechnung/5" title="Rechnung">Artikel&nbsp;1</a><p data-x=\'>Rechnung\'>Rechnung &amp; Co</p>';
        $result = $this->translateEchoed($html, [new GlossaryEntry('Rechnung', 'invoice'), new GlossaryEntry('Art', 'kind')], format: TextFormat::Html);

        $this->assertSame(str_replace('>Rechnung &amp;', '>invoice &amp;', $html), $result->text);
        $this->assertSame(1, substr_count((string) $this->bodyAt(0)[0]['Text'], '<mstrans:dictionary'));
    }

    /** Client, der $count Anfragen mit den gesendeten Texten beantwortet. */
    private function echoingProvider(int $count): AzureTranslatorProvider {
        $echo = function (RequestInterface $request): Response {
            /** @var list<array{Text: string}> $body */
            $body = json_decode((string) $request->getBody(), true);

            return $this->jsonResponse(array_map(static fn (array $item): array => ['translations' => [['text' => $item['Text']]]], $body));
        };
        $provider = new AzureTranslatorProvider('key', httpClient: $this->mockClient(array_fill(0, $count, $echo)));
        $provider->setRequestInterval(0.0);

        return $provider;
    }

    public function test_translate_batch_respects_the_character_limit(): void {
        $texts = array_map(static fn (int $i): string => str_repeat('ä', 597) . sprintf('%03d', $i), range(1, 100));

        $results = $this->echoingProvider(2)->translateBatch($texts, 'en');

        $this->assertSame($texts, array_column($results, 'text'));
        $this->assertSame([83, 17], [count($this->bodyAt(0)), count($this->bodyAt(1))]);
    }

    public function test_markup_and_surrogate_pairs_count_towards_the_character_limit(): void {
        $emoji = str_repeat('😀', 15_000);
        $this->echoingProvider(2)->translateBatch([$emoji, $emoji], 'en');
        $this->assertCount(2, $this->history, '15 000 Emoji zählen bei Azure 30 000 Zeichen');

        $terms = trim(str_repeat('Rechnung ', 400));
        $this->echoingProvider(2)->translateBatch([$terms, $terms], 'en', 'de', new TranslateOptions(glossary: [new GlossaryEntry('Rechnung', 'invoice')]));
        $this->assertCount(2, $this->history, 'Das Glossar-Markup zählt mit');
    }
}
