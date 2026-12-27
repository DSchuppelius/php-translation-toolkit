# php-translation-toolkit

Schlankes Übersetzungs-Toolkit mit Provider-Abstraktion, Cache-Port und
Providern für DeepL, Azure Translator und LibreTranslate auf Basis von
`daniel-jorg-schuppelius/php-api-toolkit` (Retry mit Backoff,
Rate-Limit-Handling, Auth-Abstraktion, Log-Redaktion).

Entwurfsgrundlage: [ADR-0010](../ckonverter-architecture/adr/0010-translation-service-with-cache.md)
(Übersetzungsdienst mit Translation-Cache und Nutzungserfassung).

## Bausteine

| Baustein | Zweck |
| --- | --- |
| `TranslationService` | Orchestrierung: Cache prüfen → Provider aufrufen → Cache füllen → Nutzung melden |
| `Contracts\Interfaces\TranslationProviderInterface` | Port für Provider (DeepL, Azure, LibreTranslate, ...) |
| `Contracts\Interfaces\TranslationCacheInterface` | Port für den globalen Übersetzungs-Cache (DB-Implementierung beim Host) |
| `Contracts\Interfaces\TranslationUsageListenerInterface` | Port für die Nutzungserfassung (Berechnungsgrundlage, auch Cache-Hits) |
| `Contracts\Interfaces\GlossaryIdStoreInterface` | Port für die Persistenz einer Provider-Glossar-ID (DeepL v3) |
| `Entities\TranslateOptions` | Format, Förmlichkeit, Glossarbegriffe je Aufruf |
| `Entities\TranslationResult` | Ergebnis inkl. `charCount`, `fromCache`, `deterministicTerminology`, `transliterated`, `fallback` |
| `Providers\DeepLProvider` | DeepL REST v2 + natives v3-Glossar; Free-Keys (`…:fx`) → api-free.deepl.com |
| `Providers\AzureTranslatorProvider` | Azure Translator v3.0 + Dynamic-Dictionary-Markup je Request |
| `Providers\LibreTranslateProvider` | Selbst gehostet, Glossar über Token-Maskierung |
| `Caches\ArrayTranslationCache` | In-Memory-Cache für Tests/Kurzläufer |
| `Stores\InMemoryGlossaryIdStore` | Glossar-ID für die Prozesslaufzeit (Tests/Kurzläufer) |
| `Providers\TransliterationProvider` | Umschrift ohne externen Dienst (deterministisch, offline) — als Notnagel in der Fallback-Kette oder für Tests; lateinische Textteile bleiben unverändert |
| `Providers\CompositeProvider` | Fallback-Kette: erster verfügbarer Provider übersetzt, fällt er aus, der nächste |
| `TranslationRegistry` | Statische Injektion für Umgebungen ohne Konstruktor-DI (analog `LoggerRegistry`) |

## Verwendung

```php
use TranslationToolkit\{TranslationRegistry, TranslationService};
use TranslationToolkit\Providers\DeepLProvider;

$service = new TranslationService(
    provider: new DeepLProvider($apiKey),
    cache: $myDbCache,            // TranslationCacheInterface, optional
    usageListener: $myUsageLog,   // TranslationUsageListenerInterface, optional
    defaultTargetLang: 'de',
);

// Direkt …
$result = $service->translate('Привет мир, как дела?');
$result->text;        // "Hallo Welt, wie geht es?"
$result->fromCache;   // false beim ersten, true beim zweiten Aufruf
$result->charCount;   // Berechnungsgrundlage (Zeichen des Quelltexts)

// … oder über die Registry (Host-Bootstrap setzt, Bibliothekscode liest)
TranslationRegistry::setService($service);
if (TranslationRegistry::isAvailable() && TranslationService::needsTranslation($text)) {
    $text = TranslationRegistry::getService()->translate($text)->text;
}
```

### Batch, Default-Optionen und Fallback

```php
use TranslationToolkit\Entities\TranslateOptions;
use TranslationToolkit\Providers\{CompositeProvider, DeepLProvider, LibreTranslateProvider};

// Viele Texte: Cache-Treffer einzeln, Misses gebündelt, gleiche Texte nur einmal
$results = $service->translateMany($verwendungszwecke, 'de', 'ru');

// Host-Defaults (z.B. Mandanten-Glossar) greifen, wenn der Aufrufer nichts übergibt
$service = new TranslationService($provider, defaultOptions: new TranslateOptions(glossary: $mandantenGlossar));

// Fallback-Kette: self-hosted zuerst, Cloud als Reserve
$provider = new CompositeProvider(new LibreTranslateProvider($url), new DeepLProvider($key));
```

Die Provider teilen einen Stapel nach den Grenzen der Anbieter: DeepL nach 50 Texten
und der Anfragegröße (128 KiB), Azure nach 100 Texten und 50 000 Zeichen samt
Glossar-Markup. LibreTranslate hat ab Werk keine Grenze; läuft die Instanz mit
`--batch-limit`, nennt `maxBatchSize` den Wert. Ein einzelner Text über der Grenze
wird nicht zerteilt, ihn weist der Anbieter ab. Scheitert ein späterer Teilstapel,
sind die gelungenen schon im Cache und dem Usage-Listener gemeldet;
`TranslationException::getPartialResults()` führt sie auf.

Was die Fallback-Kette tut, richtet sich nach dem Fehler:

| Fehler | Verhalten |
| --- | --- |
| vorübergehend (Transport, 408, 429, 5xx, verbrauchtes Kontingent) | nächster Provider, sein Ergebnis trägt `fallback` |
| Anfrage abgewiesen (übrige 4xx, Sprache nicht unterstützt) | nächster Übersetzer; eine Umschrift ersetzt das nicht |
| Zugang abgelehnt (401, 403) | Die Kette endet mit dem Fehler, denn ein falscher Schlüssel heilt nicht von selbst |

Ergebnisse mit `fallback` oder `transliterated` (nur umgeschrieben, nicht übersetzt)
legt der `TranslationService` nicht in den Cache. Beim nächsten Aufruf ist wieder der
vorgesehene Provider an der Reihe.

DeepL nimmt auch regionale Zielsprachen (`en-gb`, `en-us`, `pt-br`, `pt-pt`,
`zh-hans`, `zh-hant`, …). Das Glossar gilt für die Grundsprache und damit für alle
ihre Varianten.

### LibreTranslate: erlaubte Adressen

LibreTranslate über unverschlüsseltes `http` ist nur zu localhost und ins eigene
Netz erlaubt (private IP-Adressen, Namen ohne Punkt, Endungen wie `.internal`
oder `.lan`); jede andere Adresse braucht `https`, sonst wirft der Provider eine
`TranslationException`, bevor etwas gesendet wird. Zeigt ein öffentlich klingender
Name auf eine interne Adresse, erlaubt `allowInsecureHttp: true` die Ausnahme.

Link-Local- und Metadatenadressen (169.254.0.0/16, fe80::/10) sind immer gesperrt,
auch mit `https`, in Zahlenschreibweise und, beim eigenen Client des Providers, als
Ziel einer Weiterleitung. **Das ersetzt keine Zielprüfung:** Der Provider löst Namen nicht auf und lässt das eigene
Netz zu. Dürfen Nutzer die Adresse selbst eintragen, prüft die Anwendung das Ziel
und bindet die Verbindung an die geprüfte Adresse. Ein selbst übergebener
Guzzle-Client braucht außerdem den Weiterleitungsschutz des api-toolkit, sonst
gehen Text und Schlüssel bei einer Weiterleitung an einen fremden Host mit:

```php
new Client(['handler' => APIToolkit\API\Transport\RedirectGuard::stack()]);
```

### Glossar bei DeepL

Der DeepL-Glossar-Sync läuft nur bei geänderten Einträgen (Fingerprint im
`GlossaryIdStoreInterface` — persistente Stores vermeiden so auch über
Prozessgrenzen unnötige Requests und Glossar-Neuanlagen).

Ein neues Glossar entsteht nur, wenn noch keine ID gemerkt ist oder DeepL das
gemerkte mit 404 als unbekannt meldet (gelöscht, anderes Konto). Meldet erst die
Übersetzung den 404, gleicht der Provider das Glossar einmal ab und wiederholt
die Anfrage. Jeder andere Fehler beim Abgleich (403, 429, 5xx) kommt als
`TranslationException` beim Aufrufer an; übersetzt wird dann nicht.

`TranslationService::needsTranslation()` bildet die v1-Heuristik ab
(nicht-lateinische Zeichen und Mindestlänge), `cacheHash()` den
ADR-0010-Cache-Schlüssel `SHA-256(text|source|target|provider)`.

## Optionen: Format, Förmlichkeit, Glossar

```php
use TranslationToolkit\Entities\{GlossaryEntry, TranslateOptions};
use TranslationToolkit\Enums\{Formality, TextFormat};

$result = $service->translate('The invoice date is due', 'de', 'en', new TranslateOptions(
    format: TextFormat::Html,        // Markup schonen
    formality: Formality::More,      // förmlichere Zielsprache (DeepL)
    glossary: [new GlossaryEntry('invoice date', 'Belegdatum')],
));

$result->deterministicTerminology;   // true, wenn die Begriffe erzwungen wurden
```

Ein Cache-Treffer trägt `deterministicTerminology` und die erkannte Quellsprache des
Laufs, der die Übersetzung erzeugt hat. Glossar *und* Quellsprache stecken im
Schlüssel, der Treffer stammt also aus einem Lauf mit identischen Vorgaben.

Wie ein Provider Terminologie erzwingt, unterscheidet sich — das Ergebnis führt
mit `deterministicTerminology` die **tatsächliche** Wirkung je Aufruf:

| Provider | Mechanik | Voraussetzung |
| --- | --- | --- |
| DeepL | natives multilinguales v3-Glossar, Dictionary je Sprachpaar wird idempotent voll ersetzt | **explizite Quellsprache** — ohne `sourceLang` bleibt das Glossar ungenutzt |
| Azure Translator | `<mstrans:dictionary translation="…">Begriff</mstrans:dictionary>` je Request | schaltet automatisch auf `textType=html`; Klartext wird dafür kodiert und kommt als Klartext mit seinen Umbrüchen und Leerzeichen zurück |
| LibreTranslate | Token-Maskierung vor/nach dem Aufruf | Begriff muss im Text vorkommen, und alle Token müssen zurückkommen — sonst ist `deterministicTerminology` `false` |

Für alle Provider gilt: Leerraum am Rand zählt nicht, leere Einträge entfallen,
und steht ein Begriff mehrfach im Glossar, gilt der **erste** Eintrag. Azure und
LibreTranslate suchen die Begriffe im Text selbst: ganze Wörter ohne
Groß-/Kleinschreibung („Art" trifft nicht „Artikel"), der längste Begriff zuerst.
In HTML zählt nur der Text, nie Tags, Attribute, Skripte oder Kommentare.

Nicht-Default-Optionen gehen in den Cache-Schlüssel ein; bei Defaults bleibt er
identisch zu Einträgen ohne Optionen (bestehende Caches behalten ihre Treffer).

Für DeepL sollte die Glossar-ID persistiert werden, sonst legt jeder Prozess ein
neues Remote-Glossar an:

```php
new DeepLProvider(
    apiKey: $apiKey,
    glossaryIdStore: $myPersistentStore,   // GlossaryIdStoreInterface
    glossaryName: 'meine-app-mandant-42',
);
```

## Protokoll

Das api-toolkit protokolliert Anfragen auf Debug-Stufe. Schlüssel, Quelltexte und
Glossareinträge stehen dort als `[redacted]`.

Fehlerantworten eines Anbieters stehen seit 0.8.1 nicht mehr im Log, weil sie den
gesendeten Text wiedergeben können (LibreTranslate bei HTTP 500). Geblieben sind Status,
Antwort-Header und ein Fehlercode aus Ziffern (Azure). Die ganze Antwort liest der
Aufrufer an der Ursache der `TranslationException`:

```php
$answer = $exception->getPrevious() instanceof ApiException ? $exception->getPrevious()->getContent() : null;
```

## Qualitätssicherung

```bash
composer test        # PHPUnit
composer lint        # PHPStan (Level 8)
composer format      # Pint (Check)
composer qa          # alles
```

## Versionen

Veröffentlichungen hängen als Git-Tags (`git tag --sort=-v:refname`). Eine eigene Änderungsdatei gibt es nicht — maßgeblich sind Tags und Commit-Historie.
