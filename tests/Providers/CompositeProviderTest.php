<?php
/*
 * Created on   : Sat Aug 15 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : CompositeProviderTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Providers;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\RecordsHttp;
use TranslationToolkit\Contracts\Interfaces\TranslationProviderInterface;
use TranslationToolkit\Entities\{TranslateOptions, TranslationResult};
use TranslationToolkit\Exceptions\TranslationException;
use TranslationToolkit\Providers\{AzureTranslatorProvider, CompositeProvider, DeepLProvider, TransliterationProvider};

final class CompositeProviderTest extends TestCase {
    use RecordsHttp;

    private function fakeProvider(string $name, bool $available = true, bool $failing = false): TranslationProviderInterface {
        return new class($name, $available, $failing) implements TranslationProviderInterface {
            public int $calls = 0;

            public function __construct(
                private readonly string $name,
                private readonly bool $available,
                private readonly bool $failing,
            ) {}

            public function getName(): string {
                return $this->name;
            }

            public function isAvailable(): bool {
                return $this->available;
            }

            public function supportsGlossary(): bool {
                return true;
            }

            public function preflight(): void {
                if ($this->failing) {
                    throw new TranslationException($this->name . ' nicht erreichbar');
                }
            }

            public function translate(
                string $text,
                string $targetLang,
                ?string $sourceLang = null,
                ?TranslateOptions $options = null,
            ): TranslationResult {
                $this->calls++;
                if ($this->failing) {
                    throw new TranslationException($this->name . ' fehlgeschlagen');
                }

                return new TranslationResult($this->name . ':' . $text, $text, $targetLang, null, $this->name, mb_strlen($text));
            }

            public function translateBatch(
                array $texts,
                string $targetLang,
                ?string $sourceLang = null,
                ?TranslateOptions $options = null,
            ): array {
                return array_map(
                    fn (string $text): TranslationResult => $this->translate($text, $targetLang, $sourceLang, $options),
                    $texts
                );
            }

            public function getSupportedTargetLanguages(): array {
                return $this->name === 'primary' ? ['de', 'en'] : ['de', 'fr'];
            }
        };
    }

    public function test_requires_at_least_one_provider(): void {
        $this->expectException(TranslationException::class);
        new CompositeProvider;
    }

    public function test_name_is_stable_chain_of_all_providers(): void {
        $composite = new CompositeProvider($this->fakeProvider('primary'), $this->fakeProvider('secondary'));

        $this->assertSame('primary+secondary', $composite->getName());
    }

    public function test_first_available_provider_translates(): void {
        $composite = new CompositeProvider($this->fakeProvider('primary'), $this->fakeProvider('secondary'));

        $result = $composite->translate('Text', 'de');

        $this->assertSame('primary:Text', $result->text);
        $this->assertSame('primary', $result->provider, 'Das Ergebnis trägt den tatsächlichen Provider');
    }

    public function test_falls_back_when_primary_fails(): void {
        $composite = new CompositeProvider(
            $this->fakeProvider('primary', failing: true),
            $this->fakeProvider('secondary'),
        );

        $result = $composite->translate('Text', 'de');

        $this->assertSame('secondary:Text', $result->text);
    }

    public function test_unavailable_providers_are_skipped(): void {
        $composite = new CompositeProvider(
            $this->fakeProvider('primary', available: false),
            $this->fakeProvider('secondary'),
        );

        $this->assertTrue($composite->isAvailable());
        $this->assertSame('secondary:Text', $composite->translate('Text', 'de')->text);
    }

    public function test_throws_last_error_when_all_fail(): void {
        $composite = new CompositeProvider(
            $this->fakeProvider('primary', failing: true),
            $this->fakeProvider('secondary', failing: true),
        );

        $this->expectException(TranslationException::class);
        $this->expectExceptionMessage('secondary fehlgeschlagen');
        $composite->translate('Text', 'de');
    }

    public function test_batch_falls_back_too(): void {
        $composite = new CompositeProvider(
            $this->fakeProvider('primary', failing: true),
            $this->fakeProvider('secondary'),
        );

        $results = $composite->translateBatch(['A', 'B'], 'de');

        $this->assertSame('secondary:A', $results[0]->text);
        $this->assertSame('secondary:B', $results[1]->text);
    }

    public function test_supported_languages_are_the_union(): void {
        $composite = new CompositeProvider($this->fakeProvider('primary'), $this->fakeProvider('secondary'));

        $this->assertSame(['de', 'en', 'fr'], $composite->getSupportedTargetLanguages());
    }

    private function deepL(Response|\Closure ...$responses): DeepLProvider {
        $provider = new DeepLProvider('key', httpClient: $this->mockClient(array_values($responses)));
        $provider->setMaxRetries(1);
        $provider->setRequestInterval(0.0);

        return $provider;
    }

    /** @return iterable<string, array{int}> */
    public static function accessErrors(): iterable {
        yield 'falscher Schlüssel' => [401];
        yield 'gesperrter Schlüssel' => [403];
    }

    #[DataProvider('accessErrors')]
    public function test_a_refused_key_is_reported_instead_of_covered_up(int $status): void {
        $composite = new CompositeProvider($this->deepL(new Response($status)), $this->fakeProvider('secondary'), new TransliterationProvider);

        $this->expectException(TranslationException::class);
        $this->expectExceptionCode($status);
        $composite->translate('Sehr geehrte Damen und Herren', 'en');
    }

    /** @return iterable<string, array{int}> */
    public static function outages(): iterable {
        yield 'Rate-Limit' => [429];
        yield 'Kontingent' => [456];
        yield 'Zeitüberschreitung' => [408];
        yield 'Störung' => [503];
    }

    #[DataProvider('outages')]
    public function test_a_stand_in_for_an_outage_is_recognizable(int $status): void {
        $translated = (new CompositeProvider($this->deepL(new Response($status)), $this->fakeProvider('secondary'), new TransliterationProvider))->translate('Привет', 'en');
        $this->assertSame('secondary:Привет', $translated->text);
        $this->assertTrue($translated->fallback);
        $this->assertFalse($translated->transliterated);

        $transliterated = (new CompositeProvider($this->deepL(new Response($status)), new TransliterationProvider))->translate('Привет', 'en');
        $this->assertSame('Privet', $transliterated->text);
        $this->assertTrue($transliterated->fallback);
        $this->assertTrue($transliterated->transliterated);
    }

    public function test_a_declined_request_goes_to_the_next_translator_but_is_never_transliterated(): void {
        $declining = fn (): DeepLProvider => $this->deepL(new Response(400));
        $result = (new CompositeProvider($declining(), $this->fakeProvider('secondary')))->translate('Привет', 'en');
        $this->assertSame('secondary:Привет', $result->text);
        $this->assertFalse($result->fallback);

        $this->expectException(TranslationException::class);
        $this->expectExceptionCode(400);
        (new CompositeProvider($declining(), new TransliterationProvider))->translate('Привет', 'en');
    }

    public function test_an_unsupported_language_goes_to_the_next_translator_but_is_never_transliterated(): void {
        $this->assertSame('secondary:Text', (new CompositeProvider($this->deepL(), $this->fakeProvider('secondary')))->translate('Text', 'tlh')->text);

        $this->expectException(TranslationException::class);
        $this->expectExceptionMessage('Zielsprache "tlh"');
        (new CompositeProvider($this->deepL(), new TransliterationProvider))->translate('Text', 'tlh');
    }

    public function test_an_exhausted_free_quota_at_azure_is_no_key_error(): void {
        $quota = $this->jsonResponse(['error' => ['code' => 403001, 'message' => 'The operation is not allowed because the subscription has exceeded its free quota.']], 403);
        $azure = new AzureTranslatorProvider('key', httpClient: $this->mockClient([$quota]));

        $this->assertTrue((new CompositeProvider($azure, $this->fakeProvider('secondary')))->translate('Text', 'de')->fallback);
    }

    public function test_the_next_provider_translates_only_what_is_missing(): void {
        $texts = array_map(static fn (int $i): string => "Text {$i}", range(1, 60));
        $composite = new CompositeProvider($this->deepL($this->deepLEcho('deepl:'), new Response(500)), $this->fakeProvider('secondary'));

        $results = $composite->translateBatch($texts, 'en');

        $this->assertSame($texts, array_column($results, 'sourceText'));
        $this->assertSame(['deepl:Text 50', 'secondary:Text 51'], [$results[49]->text, $results[50]->text]);
        $this->assertSame([false, true], [$results[49]->fallback, $results[50]->fallback]);
    }

    public function test_a_failing_chain_still_reports_what_was_translated(): void {
        $composite = new CompositeProvider($this->deepL($this->deepLEcho(), new Response(500)), $this->fakeProvider('secondary', failing: true));

        try {
            $composite->translateBatch(array_map(static fn (int $i): string => "Text {$i}", range(1, 60)), 'en');
            $this->fail('Erwartet: TranslationException');
        } catch (TranslationException $e) {
            $this->assertSame('secondary fehlgeschlagen', $e->getMessage());
            $this->assertCount(50, $e->getPartialResults());
        }
    }
}
