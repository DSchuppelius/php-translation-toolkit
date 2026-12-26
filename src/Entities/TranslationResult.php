<?php
/*
 * Created on   : Sat Aug 15 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : TranslationResult.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace TranslationToolkit\Entities;

/**
 * Ergebnis einer Übersetzung.
 */
final class TranslationResult {
    public function __construct(
        /** Der übersetzte Text */
        public readonly string $text,
        /** Der ursprüngliche Quelltext */
        public readonly string $sourceText,
        /** Zielsprache (ISO 639-1, kleingeschrieben) */
        public readonly string $targetLang,
        /** Erkannte Quellsprache oder null, wenn unbekannt */
        public readonly ?string $detectedSourceLang,
        /** Provider-Name (z.B. "deepl") */
        public readonly string $provider,
        /** Zeichenanzahl des Quelltexts (Berechnungsgrundlage) */
        public readonly int $charCount,
        /** true, wenn kein Provider-Aufruf nötig war: Cache-Treffer oder Wiederholung im selben Stapel */
        public readonly bool $fromCache = false,
        /**
         * Wurden die übergebenen Glossarbegriffe deterministisch erzwungen?
         * false auch dann, wenn der Provider Glossare grundsätzlich
         * beherrscht, aber keine Begriffe übergeben wurden oder
         * Voraussetzungen fehlten (z.B. DeepL ohne Quellsprache). Ein
         * Cache-Treffer trägt den Wert des Laufs, der die Übersetzung erzeugt
         * hat; er lief mit denselben Vorgaben.
         */
        public readonly bool $deterministicTerminology = false,
        /** true, wenn der Text nur in lateinische Schrift umgeschrieben und nicht übersetzt wurde */
        public readonly bool $transliterated = false,
        /** true, wenn ein nachrangiger Provider für einen vorübergehend ausgefallenen eingesprungen ist */
        public readonly bool $fallback = false,
    ) {}

    /** Dasselbe Ergebnis mit anderer Herkunftsangabe. */
    public function with(?bool $fromCache = null, ?bool $fallback = null): self {
        return new self(
            text: $this->text,
            sourceText: $this->sourceText,
            targetLang: $this->targetLang,
            detectedSourceLang: $this->detectedSourceLang,
            provider: $this->provider,
            charCount: $this->charCount,
            fromCache: $fromCache ?? $this->fromCache,
            deterministicTerminology: $this->deterministicTerminology,
            transliterated: $this->transliterated,
            fallback: $fallback ?? $this->fallback,
        );
    }
}
