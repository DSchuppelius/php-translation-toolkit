<?php
/*
 * Created on   : Sat Aug 15 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : TranslationServiceTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Tests\Support\RecordsHttp;
use TranslationToolkit\Caches\ArrayTranslationCache;
use TranslationToolkit\Contracts\Interfaces\{TranslationProviderInterface, TranslationUsageListenerInterface};
use TranslationToolkit\Entities\{GlossaryEntry, TranslateOptions, TranslationResult};
use TranslationToolkit\Enums\{Formality, TextFormat};
use TranslationToolkit\Exceptions\TranslationException;
use TranslationToolkit\Providers\{AzureTranslatorProvider, CompositeProvider, DeepLProvider, TransliterationProvider};
use TranslationToolkit\TranslationService;

final class TranslationServiceTest extends TestCase {
    use RecordsHttp;

    private int $providerCalls = 0;
    private int $batchCalls = 0;

    private function createProvider(string $translated = 'Hallo Welt'): TranslationProviderInterface {
        $test = $this;

        return new class($test, $translated) implements TranslationProviderInterface {
            public function __construct(private readonly TranslationServiceTest $test, private readonly string $translated) {}

            public function getName(): string {
                return 'fake';
            }

            public function isAvailable(): bool {
                return true;
            }

            public function supportsGlossary(): bool {
                return true;
            }

            public function preflight(): void {}

            public function translate(
                string $text,
                string $targetLang,
                ?string $sourceLang = null,
                ?TranslateOptions $options = null,
            ): TranslationResult {
                $this->test->countProviderCall();

                return new TranslationResult(
                    text: $this->translated,
                    sourceText: $text,
                    targetLang: $targetLang,
                    detectedSourceLang: 'ru',
                    provider: 'fake',
                    charCount: mb_strlen($text),
                    fromCache: false,
                    deterministicTerminology: $options !== null && $options->hasGlossary(),
                );
            }

            public function translateBatch(
                array $texts,
                string $targetLang,
                ?string $sourceLang = null,
                ?TranslateOptions $options = null,
            ): array {
                $this->test->countBatchCall();

                return array_map(
                    fn (string $text): TranslationResult => $this->translate($text, $targetLang, $sourceLang, $options),
                    $texts
                );
            }

            public function getSupportedTargetLanguages(): array {
                return ['de', 'en'];
            }
        };
    }

    public function countProviderCall(): void {
        $this->providerCalls++;
    }

    public function countBatchCall(): void {
        $this->batchCalls++;
    }

    public function test_translate_uses_provider_and_fills_cache(): void {
        $cache = new ArrayTranslationCache;
        $service = new TranslationService($this->createProvider(), $cache);

        $result = $service->translate('Привет мир, как дела?');

        $this->assertSame('Hallo Welt', $result->text);
        $this->assertFalse($result->fromCache);
        $this->assertSame('de', $result->targetLang);
        $this->assertSame(1, $this->providerCalls);
        $this->assertSame(1, $cache->count());
    }

    public function test_second_translate_is_served_from_cache(): void {
        $cache = new ArrayTranslationCache;
        $service = new TranslationService($this->createProvider(), $cache);

        $service->translate('Привет мир, как дела?');
        $result = $service->translate('Привет мир, как дела?');

        $this->assertTrue($result->fromCache);
        $this->assertSame('Hallo Welt', $result->text);
        $this->assertSame(1, $this->providerCalls, 'Provider darf beim Cache-Hit nicht erneut aufgerufen werden');
    }

    public function test_empty_text_skips_provider(): void {
        $service = new TranslationService($this->createProvider());

        $result = $service->translate('   ');

        $this->assertSame('   ', $result->text);
        $this->assertSame(0, $result->charCount);
        $this->assertSame(0, $this->providerCalls);
    }

    public function test_usage_listener_receives_api_and_cache_results(): void {
        $recorded = [];
        $listener = new class($recorded) implements TranslationUsageListenerInterface {
            /** @param list<TranslationResult> $recorded */
            public function __construct(public array &$recorded) {}

            public function onTranslation(TranslationResult $result): void {
                $this->recorded[] = $result;
            }
        };

        $service = new TranslationService($this->createProvider(), new ArrayTranslationCache, $listener);
        $service->translate('Привет мир, как дела?');
        $service->translate('Привет мир, как дела?');

        $this->assertCount(2, $listener->recorded);
        $this->assertFalse($listener->recorded[0]->fromCache);
        $this->assertTrue($listener->recorded[1]->fromCache);
    }

    public function test_options_are_passed_to_provider(): void {
        $service = new TranslationService($this->createProvider());

        $result = $service->translate('Привет мир, как дела?', 'de', 'ru', new TranslateOptions(
            glossary: [new GlossaryEntry('мир', 'Welt')]
        ));

        $this->assertTrue($result->deterministicTerminology);
    }

    public function test_differing_options_do_not_share_a_cache_entry(): void {
        $cache = new ArrayTranslationCache;
        $service = new TranslationService($this->createProvider(), $cache);

        $service->translate('Привет мир, как дела?', 'de');
        $service->translate('Привет мир, как дела?', 'de', null, new TranslateOptions(
            glossary: [new GlossaryEntry('мир', 'Welt')]
        ));

        $this->assertSame(2, $this->providerCalls, 'Glossar verändert das Ergebnis — kein Cache-Treffer');
        $this->assertSame(2, $cache->count());
    }

    public function test_cache_hit_carries_metadata_of_original_run(): void {
        $cache = new ArrayTranslationCache;
        $service = new TranslationService($this->createProvider(), $cache);
        $options = new TranslateOptions(glossary: [new GlossaryEntry('мир', 'Welt')]);

        $service->translate('Привет мир, как дела?', 'de', null, $options);
        $result = $service->translate('Привет мир, как дела?', 'de', null, $options);

        $this->assertTrue($result->fromCache);
        $this->assertSame(1, $this->providerCalls);
        // Der Cache speichert die Metadaten des Ursprungslaufs: dort wurde
        // die Terminologie erzwungen und die Quellsprache erkannt.
        $this->assertTrue($result->deterministicTerminology);
        $this->assertSame('ru', $result->detectedSourceLang);
    }

    public function test_needs_translation_heuristic(): void {
        // Kurzer Text: keine Übersetzung (v1: strlen > 12)
        $this->assertFalse(TranslationService::needsTranslation('Привет'));
        // Langer kyrillischer Text: Übersetzung
        $this->assertTrue(TranslationService::needsTranslation('Привет мир, как дела?'));
        // Langer lateinischer Text: keine Übersetzung
        $this->assertFalse(TranslationService::needsTranslation('SEPA Überweisung Miete Januar'));
        // Han-Zeichen mit angepasster Mindestlänge
        $this->assertTrue(TranslationService::needsTranslation('風間 圭介', 4));
    }

    public function test_cache_hash_is_stable_and_distinct(): void {
        $a = TranslationService::cacheHash('Text', null, 'de', 'deepl');
        $b = TranslationService::cacheHash('Text', null, 'de', 'deepl');
        $c = TranslationService::cacheHash('Text', null, 'en', 'deepl');

        $this->assertSame($a, $b);
        $this->assertNotSame($a, $c);
    }

    public function test_default_options_keep_the_legacy_cache_hash(): void {
        $withoutOptions = TranslationService::cacheHash('Text', null, 'de', 'deepl');
        $withDefaults = TranslationService::cacheHash('Text', null, 'de', 'deepl', new TranslateOptions);

        $this->assertSame($withoutOptions, $withDefaults, 'Defaults dürfen bestehende Cache-Einträge nicht entwerten');
    }

    public function test_non_default_options_change_the_cache_hash(): void {
        $plain = TranslationService::cacheHash('Text', null, 'de', 'deepl');
        $html = TranslationService::cacheHash('Text', null, 'de', 'deepl', new TranslateOptions(format: TextFormat::Html));
        $formal = TranslationService::cacheHash('Text', null, 'de', 'deepl', new TranslateOptions(formality: Formality::More));
        $glossary = TranslationService::cacheHash('Text', null, 'de', 'deepl', new TranslateOptions(
            glossary: [new GlossaryEntry('a', 'b')]
        ));

        $this->assertCount(4, array_unique([$plain, $html, $formal, $glossary]));
    }
    public function test_translate_many_mixes_cache_hits_and_batch(): void {
        $cache = new ArrayTranslationCache;
        $service = new TranslationService($this->createProvider(), $cache);

        // Ersten Text vorwärmen -> beim Batch-Lauf ein Cache-Hit, ein Miss
        $service->translate('Привет мир, как дела?');
        $results = $service->translateMany(['Привет мир, как дела?', 'Дополнительный текст', '  ']);

        $this->assertCount(3, $results);
        $this->assertTrue($results[0]->fromCache);
        $this->assertFalse($results[1]->fromCache);
        $this->assertSame('  ', $results[2]->text, 'Leertext bleibt unverändert');
        $this->assertSame(1, $this->batchCalls, 'Nur die Misses gehen als EIN Batch an den Provider');
        $this->assertSame(2, $cache->count());
    }

    public function test_translate_many_preserves_input_order(): void {
        $service = new TranslationService($this->createProvider(), new ArrayTranslationCache);

        $results = $service->translateMany(['Первый текст очень длинный', 'Второй текст очень длинный']);

        $this->assertSame('Первый текст очень длинный', $results[0]->sourceText);
        $this->assertSame('Второй текст очень длинный', $results[1]->sourceText);
    }

    public function test_default_options_apply_when_caller_passes_none(): void {
        $service = new TranslationService(
            $this->createProvider(),
            defaultOptions: new TranslateOptions(glossary: [new GlossaryEntry('мир', 'Welt')]),
        );

        $result = $service->translate('Привет мир, как дела?', 'de', 'ru');

        $this->assertTrue($result->deterministicTerminology, 'Default-Optionen (Mandanten-Glossar) müssen greifen');
    }

    public function test_explicit_options_override_default_options(): void {
        $service = new TranslationService(
            $this->createProvider(),
            defaultOptions: new TranslateOptions(glossary: [new GlossaryEntry('мир', 'Welt')]),
        );

        $result = $service->translate('Привет мир, как дела?', 'de', 'ru', new TranslateOptions);

        $this->assertFalse($result->deterministicTerminology, 'Explizite Optionen müssen die Defaults ersetzen');
    }

    /** @return TranslationUsageListenerInterface&object{recorded: list<TranslationResult>} */
    private function usageListener(): TranslationUsageListenerInterface {
        return new class implements TranslationUsageListenerInterface {
            /** @var list<TranslationResult> */
            public array $recorded = [];

            public function onTranslation(TranslationResult $result): void {
                $this->recorded[] = $result;
            }
        };
    }

    public function test_a_transliteration_is_not_kept_as_a_translation(): void {
        $cache = new ArrayTranslationCache;
        $deepL = new DeepLProvider('key', httpClient: $this->mockClient([new Response(456), $this->deepLEcho('en:')]));
        $service = new TranslationService(new CompositeProvider($deepL, new TransliterationProvider), $cache);

        $stopgap = $service->translate('Привет мир', 'en');
        $this->assertSame('Privet mir', $stopgap->text);
        $this->assertTrue($stopgap->transliterated);
        $this->assertTrue($stopgap->fallback);
        $this->assertSame(0, $cache->count());

        $result = $service->translate('Привет мир', 'en');
        $this->assertSame('en:Привет мир', $result->text);
        $this->assertSame('deepl', $result->provider);
        $this->assertFalse($result->fallback);
        $this->assertSame(1, $cache->count());
    }

    public function test_a_transliteration_is_not_cached_without_a_chain_either(): void {
        $cache = new ArrayTranslationCache;
        $unconfigured = new CompositeProvider(new DeepLProvider(''), new TransliterationProvider);

        foreach ([new TransliterationProvider, $unconfigured] as $provider) {
            $service = new TranslationService($provider, $cache);
            $results = [$service->translate('Привет мир', 'en'), ...$service->translateMany(['Привет мир'], 'en')];

            foreach ($results as $result) {
                $this->assertTrue($result->transliterated);
                $this->assertFalse($result->fallback, 'Es ist kein Provider ausgefallen');
                $this->assertFalse($result->fromCache);
            }
        }
        $this->assertSame(0, $cache->count());
    }

    public function test_the_translation_of_a_stand_in_is_cached_only_when_the_first_choice_declined(): void {
        $cache = new ArrayTranslationCache;
        $azureAnswer = fn (): Response => $this->jsonResponse([['translations' => [['text' => 'Hello']]]]);

        $deepL = new DeepLProvider('key', httpClient: $this->mockClient([new Response(500), new Response(400)]));
        $azure = new AzureTranslatorProvider('key', httpClient: $this->mockClient([$azureAnswer, $azureAnswer]));
        $service = new TranslationService(new CompositeProvider($deepL, $azure), $cache);

        $this->assertTrue($service->translate('Hallo', 'en')->fallback);
        $this->assertSame(0, $cache->count(), 'DeepL war nur gestört und kommt wieder an die Reihe');

        $this->assertFalse($service->translate('Hallo', 'en')->fallback);
        $this->assertSame(1, $cache->count(), 'DeepL weist die Anfrage ab, daran ändert ein neuer Versuch nichts');
    }

    public function test_translate_many_sends_a_repeated_text_once(): void {
        $usage = $this->usageListener();
        $service = new TranslationService(new DeepLProvider('key', httpClient: $this->mockClient([$this->deepLEcho('en:')])), new ArrayTranslationCache, $usage);

        $results = $service->translateMany(['Hallo Welt', 'Guten Tag', 'Hallo Welt', '', 'Hallo Welt'], 'en');

        $this->assertSame(['Hallo Welt', 'Guten Tag'], $this->bodyAt(0)['text']);
        $this->assertSame(['en:Hallo Welt', 'en:Guten Tag', 'en:Hallo Welt', '', 'en:Hallo Welt'], array_column($results, 'text'));
        $this->assertSame([false, false, true, false, true], array_column($results, 'fromCache'));
        $this->assertCount(4, $usage->recorded);
        $this->assertCount(2, array_filter($usage->recorded, static fn (TranslationResult $r): bool => !$r->fromCache), 'Abgerechnet wird jeder Text einmal');
    }

    public function test_finished_batches_are_kept_and_reported_when_a_later_one_fails(): void {
        $texts = array_map(static fn (int $i): string => "Text {$i}", range(1, 120));
        $cache = new ArrayTranslationCache;
        $usage = $this->usageListener();
        $deepL = new DeepLProvider('key', httpClient: $this->mockClient([$this->deepLEcho(), $this->deepLEcho(), new Response(500), $this->deepLEcho()]));
        $deepL->setRequestInterval(0.0);
        $service = new TranslationService($deepL, $cache, $usage);

        try {
            $service->translateMany($texts, 'en');
            $this->fail('Erwartet: TranslationException');
        } catch (TranslationException $e) {
            $this->assertSame(500, $e->getCode());
            $this->assertSame(array_slice($texts, 0, 100), array_column($e->getPartialResults(), 'sourceText'));
        }
        $this->assertSame(100, $cache->count());
        $this->assertCount(100, $usage->recorded);

        $this->assertSame($texts, array_column($service->translateMany($texts, 'en'), 'text'));
        $this->assertSame(array_slice($texts, 100), $this->bodyAt(3)['text'], 'Der zweite Lauf sendet nur, was noch fehlt');
    }
}
