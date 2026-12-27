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

use APIToolkit\Exceptions\ApiException;
use ERRORToolkit\LoggerRegistry;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Tests\Support\RecordsHttp;
use TranslationToolkit\Entities\{GlossaryEntry, TranslateOptions};
use TranslationToolkit\Exceptions\TranslationException;
use TranslationToolkit\Providers\{AbstractHttpTranslationProvider, AzureTranslatorProvider, DeepLProvider, LibreTranslateProvider};

/**
 * Quelltexte und Glossar sind Kundendaten: Sie gehören weder auf Debug-Stufe noch über eine Fehlerantwort ins Log.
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
        $log = $this->recordLog();
        $provider = $this->provider($class, array_map(fn (array $answer) => $this->jsonResponse($answer), $answers));
        $provider->translate('Vertrauliches Angebot Kranich', 'en', 'de', new TranslateOptions(glossary: [new GlossaryEntry('Kranich', 'crane')]));

        $this->assertStringContainsString('Sending POST request', $log->written);
        foreach (['Vertrauliches', 'Kranich', 'crane', 'api-key'] as $content) {
            $this->assertStringNotContainsString($content, $log->written);
        }
    }

    /** @return iterable<string, array{class-string<AbstractHttpTranslationProvider>, int, array<string, mixed>, string}> */
    public static function errorAnswers(): iterable {
        yield 'LibreTranslate' => [LibreTranslateProvider::class, 500, ['error' => 'Cannot translate text: Vertrauliches Angebot'], ''];
        yield 'Azure' => [AzureTranslatorProvider::class, 400, ['error' => ['code' => 400036, 'message' => 'Vertrauliches Angebot']], '400036'];
        yield 'DeepL' => [DeepLProvider::class, 400, ['message' => 'Bad request', 'detail' => 'Vertrauliches Angebot'], ''];
    }

    /**
     * @param class-string<AbstractHttpTranslationProvider> $class
     * @param array<string, mixed> $answer
     */
    #[DataProvider('errorAnswers')]
    public function test_error_answers_are_logged_without_their_content(string $class, int $status, array $answer, string $code): void {
        $log = $this->recordLog();
        $body = (string) json_encode($answer);
        $provider = $this->provider($class, [new Response($status, ['Content-Type' => 'application/json'], $body)]);

        try {
            $provider->translate('Vertrauliches Angebot', 'en', 'de');
            $this->fail('Der Fehler des Anbieters kam nicht an');
        } catch (TranslationException $e) {
            $this->assertInstanceOf(ApiException::class, $e->getPrevious());
            $this->assertSame($body, $e->getPrevious()->getContent());
            $this->assertStringNotContainsString('Vertrauliches', $e->getMessage());
        }

        $this->assertStringNotContainsString('Vertrauliches', $log->written);
        $this->assertStringContainsString('"status_code":' . $status, $log->written);
        $this->assertStringContainsString('nicht protokolliert', $log->written);
        if ($code !== '') {
            $this->assertStringContainsString('Fehlercode ' . $code, $log->written);
        }
    }

    /** @return AbstractLogger&object{written: string} */
    private function recordLog(): AbstractLogger {
        $log = new class extends AbstractLogger {
            public string $written = '';

            public function log($level, string|\Stringable $message, array $context = []): void {
                $this->written .= $message . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
            }
        };
        LoggerRegistry::setLogger($log);

        return $log;
    }

    /**
     * @param class-string<AbstractHttpTranslationProvider> $class
     * @param list<Response> $responses
     */
    private function provider(string $class, array $responses): AbstractHttpTranslationProvider {
        $client = $this->mockClient($responses);

        return match ($class) {
            DeepLProvider::class => new DeepLProvider('api-key', httpClient: $client),
            AzureTranslatorProvider::class => new AzureTranslatorProvider('api-key', httpClient: $client),
            default => new LibreTranslateProvider('https://lt.example.test', 'api-key', httpClient: $client),
        };
    }
}
