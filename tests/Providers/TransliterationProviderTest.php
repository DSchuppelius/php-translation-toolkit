<?php
/*
 * Created on   : Mon Sep 01 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : TransliterationProviderTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Providers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TranslationToolkit\Providers\TransliterationProvider;

final class TransliterationProviderTest extends TestCase {
    private TransliterationProvider $provider;

    protected function setUp(): void {
        $this->provider = new TransliterationProvider;
    }

    public function test_romanizes_cyrillic(): void {
        // Der Anlass: DATEV-ASCII kann Kyrillisch nicht abbilden und schriebe sonst
        // Fragezeichen — der Empfänger wäre nicht mehr erkennbar.
        $result = $this->provider->translate('АРХЦЕНТЪР-А ООД', 'de');

        self::assertSame('ARHCENT"R-A OOD', $result->text);
        self::assertSame('АРХЦЕНТЪР-А ООД', $result->sourceText);
        self::assertSame('transliteration', $result->provider);
    }

    public function test_romanizes_katakana(): void {
        self::assertSame('kazama keisuke', $this->provider->translate('カザマ ケイスケ', 'de')->text);
    }

    public function test_removes_diacritics_that_ascii_targets_cannot_hold(): void {
        // Ohne "[:Nonspacing Mark:] Remove" bliebe aus dem bulgarischen "Ъ" ein "Ŭ" übrig.
        self::assertMatchesRegularExpression('/^[\x00-\x7F]+$/', $this->provider->translate('Енергия за м.04', 'de')->text);
    }

    public function test_leaves_latin_text_untouched(): void {
        // Auch deutsche Umlaute: Latin-ASCII würde sie sonst zu "ae"/"oe" abbauen.
        self::assertSame('Grüße aus München', $this->provider->translate('Grüße aus München', 'de')->text);
        self::assertSame('Ecovis Accounting', $this->provider->translate('Ecovis Accounting', 'de')->text);
    }

    public function test_batch_keeps_input_order(): void {
        $results = $this->provider->translateBatch(['Вода', 'Ecovis', 'カザマ'], 'de');

        self::assertSame(['Voda', 'Ecovis', 'kazama'], array_map(static fn ($r): string => $r->text, $results));
    }

    public function test_is_available_and_has_no_glossary(): void {
        self::assertTrue($this->provider->isAvailable(), 'Ohne API ist der Provider immer einsatzbereit');
        self::assertFalse($this->provider->supportsGlossary(), 'Eine Umschrift kennt keine Terminologie');
    }

    /** @return iterable<string, array{string, string}> */
    public static function mixedTexts(): iterable {
        yield 'Umlaute neben Kyrillisch' => ['Müller & Söhne (Мюллер)', 'Müller & Söhne (Muller)'];
        yield 'zerlegter Umlaut' => ["Mu\u{0308}ller Мюллер", "Mu\u{0308}ller Muller"];
        yield 'Zeichen zwischen lateinischen Wörtern' => ['Größe – 5 € für カザマ。', 'Größe – 5 € für kazama.'];
        yield 'Dehnungsstrich gehört zum Wort' => ['Café コーヒー', 'Café kohi'];
        yield 'Kyrillisch zwischen Latein' => ['Straße Вода Straße', 'Straße Voda Straße'];
    }

    #[DataProvider('mixedTexts')]
    public function test_latin_parts_of_a_mixed_text_stay_untouched(string $text, string $expected): void {
        self::assertSame($expected, $this->provider->translate($text, 'de')->text);
    }

    public function test_the_result_is_marked_as_transliteration(): void {
        self::assertTrue($this->provider->translate('Вода', 'de')->transliterated);
        self::assertTrue($this->provider->translate('Wasser', 'en')->transliterated, 'Auch unveränderter Text ist nicht übersetzt');
    }
}
