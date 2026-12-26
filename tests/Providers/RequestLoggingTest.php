<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : RequestLoggingTest.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace Tests\Providers;

use ERRORToolkit\LoggerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Tests\Support\RecordsHttp;
use TranslationToolkit\Entities\{GlossaryEntry, TranslateOptions};
use TranslationToolkit\Providers\{AbstractHttpTranslationProvider, AzureTranslatorProvider, DeepLProvider, LibreTranslateProvider};

/**
 * Quelltexte und Glossar sind Kundendaten: Sie gehören auch auf Debug-Stufe nicht ins Log.
 */
final class RequestLoggingTest extends TestCase {
    use RecordsHttp;

    protected function tearDown(): void {
        LoggerRegistry::resetLogger();
    }

    /** @return iterable<string, array{class-string<AbstractHttpTranslationProvider>, list<array<array-key, mixed>>}> */
    public static function providers(): iterable {
        yield 'DeepL' => [DeepLProvider::class, [['glossary_id' => 'gl-1'], ['translations' => [['text' => 'x']]]]];
        yield 'Azure' => [AzureTranslatorProvider::class, [[['translations' => [['text' => 'x']]]]]];
        yield 'LibreTranslate' => [LibreTranslateProvider::class, [['translatedText' => ['x']]]];
    }

    /**
     * @param class-string<AbstractHttpTranslationProvider> $class
     * @param list<array<array-key, mixed>> $answers
     */
    #[DataProvider('providers')]
    public function test_requests_are_logged_without_texts_and_glossary(string $class, array $answers): void {
        $log = new class extends AbstractLogger {
            public string $written = '';

            public function log($level, string|\Stringable $message, array $context = []): void {
                $this->written .= $message . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
            }
        };
        LoggerRegistry::setLogger($log);

        $client = $this->mockClient(array_map(fn (array $answer) => $this->jsonResponse($answer), $answers));
        $provider = match ($class) {
            DeepLProvider::class => new DeepLProvider('api-key', httpClient: $client),
            AzureTranslatorProvider::class => new AzureTranslatorProvider('api-key', httpClient: $client),
            default => new LibreTranslateProvider('https://lt.example.test', 'api-key', httpClient: $client),
        };
        $provider->translate('Vertrauliches Angebot Kranich', 'en', 'de', new TranslateOptions(glossary: [new GlossaryEntry('Kranich', 'crane')]));

        $this->assertStringContainsString('Sending POST request', $log->written);
        foreach (['Vertrauliches', 'Kranich', 'crane', 'api-key'] as $content) {
            $this->assertStringNotContainsString($content, $log->written);
        }
    }
}
