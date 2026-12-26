<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : GlossaryMatcher.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace TranslationToolkit\Helper;

use Closure;
use CommonToolkit\Helper\Data\StringHelper;
use TranslationToolkit\Entities\GlossaryEntry;
use TranslationToolkit\Exceptions\TranslationException;

/**
 * Findet Glossarbegriffe in einem Text und ersetzt sie in einem einzigen Durchgang: ganze Wörter,
 * ohne Groß-/Kleinschreibung, der längste Begriff zuerst. Was der Provider einsetzt (Token, Markup),
 * wird nie erneut durchsucht.
 *
 * StringHelper::replaceWords() genügt dafür nicht: Es kennt keinen Rückruf je Fundstelle und
 * findet in Schriften ohne Leerzeichen keinen Begriff innerhalb eines Satzes.
 *
 * @internal Baustein der Provider ohne eigenes Glossar.
 */
final class GlossaryMatcher {
    /**
     * Zeichen, die ein Wort fortsetzen. Ausgenommen sind Schriften, die Wörter nicht durch
     * Leerzeichen trennen, und Koreanisch, das Partikel anhängt.
     */
    private const WORD_CHARACTER = '(?![\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}])[\p{L}\p{M}\p{N}_]';

    /** Jede Stelle außer der zwischen zwei Wortzeichen. */
    private const BOUNDARY = '(?!(?<=' . self::WORD_CHARACTER . ')(?=' . self::WORD_CHARACTER . '))';

    /** Kommentar, Skript- oder Stilblock, Tag; ein ">" in Anführungszeichen beendet das Tag nicht. */
    private const HTML_MARKUP = '~('
        . '<!--.*?(?:-->|\z)'
        . '|<script\b.*?(?:</script\s*>|\z)'
        . '|<style\b.*?(?:</style\s*>|\z)'
        . '|<[a-z/!?](?:(?:"[^"]*"|\'[^\']*\'|[^"\'>]++)*+>|[^>]*+>?)'
        . ')~is';

    /** @var list<GlossaryEntry> längster Begriff zuerst */
    private readonly array $entries;

    /** @param list<GlossaryEntry> $entries wirksame Einträge, bei gleichem Begriff gilt der erste */
    public function __construct(array $entries) {
        usort($entries, static fn (GlossaryEntry $a, GlossaryEntry $b): int => mb_strlen($b->term) <=> mb_strlen($a->term));
        $this->entries = $entries;
    }

    /**
     * Matcher mit den Begriffen, die im Text vorkommen — spart bei vielen Abschnitten die Suche
     * nach dem ganzen Glossar.
     *
     * @throws TranslationException wenn der Text kein gültiges UTF-8 ist
     */
    public function narrowedTo(string $text): self {
        return new self(array_values(array_filter(
            $this->entries,
            static fn (GlossaryEntry $entry): bool => self::occurrences($entry, $text) !== []
        )));
    }

    /**
     * @param Closure(string, GlossaryEntry): string $mark Ersatz für eine Fundstelle
     * @param (Closure(string): string)|null $rest Umwandlung des übrigen Textes
     * @throws TranslationException wenn der Text kein gültiges UTF-8 ist
     */
    public function replaceInText(string $text, Closure $mark, ?Closure $rest = null): string {
        $result = '';
        foreach ($this->split($text) as [$part, $entry]) {
            $result .= match (true) {
                $entry !== null => $mark($part, $entry),
                $rest !== null => $rest($part),
                default => $part,
            };
        }

        return $result;
    }

    /**
     * Wie {@see self::replaceInText()}, aber nur in den Textknoten. Verglichen wird der dekodierte
     * Text; $mark liefert HTML. Knoten ohne Fundstelle bleiben, wie sie sind.
     *
     * @param Closure(string, GlossaryEntry): string $mark
     * @throws TranslationException wenn der Text kein gültiges UTF-8 ist
     */
    public function replaceInHtml(string $html, Closure $mark): string {
        $matcher = $this->narrowedTo(StringHelper::htmlEntitiesToText($html));
        if ($matcher->entries === []) {
            return $html;
        }

        // Ungerade Teile sind Markup
        $parts = preg_split(self::HTML_MARKUP, $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            throw self::failed();
        }

        foreach ($parts as $i => $part) {
            $text = $i % 2 === 0 ? StringHelper::htmlEntitiesToText($part) : '';
            if ($text !== '' && $matcher->narrowedTo($text)->entries !== []) {
                $parts[$i] = $matcher->replaceInText($text, $mark, self::escape(...));
            }
        }

        return implode('', $parts);
    }

    /** Text als Inhalt eines HTML-Elements. */
    public static function escape(string $text): string {
        return htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Zerlegt den Text an den Fundstellen; übriger Text steht ohne Eintrag.
     *
     * @return list<array{string, GlossaryEntry|null}>
     */
    private function split(string $text): array {
        $hits = [];
        foreach ($this->entries as $entry) {
            foreach (self::occurrences($entry, $text) as [$found, $offset]) {
                // Der längste Begriff steht schon da; nur die genaue Schreibweise geht vor („Arm" und „arm")
                if (!isset($hits[$offset]) || ($hits[$offset][0] === $found && $entry->term === $found)) {
                    $hits[$offset] = [$found, $entry];
                }
            }
        }
        ksort($hits);

        $parts = [];
        $end = 0;
        foreach ($hits as $offset => [$found, $entry]) {
            if ($offset >= $end) {
                $parts[] = [substr($text, $end, $offset - $end), null];
                $parts[] = [$found, $entry];
                $end = $offset + strlen($found);
            }
        }
        $parts[] = [substr($text, $end), null];

        return $parts;
    }

    /**
     * Bewusst ein Muster je Begriff: Eines aus Tausenden Begriffen lehnt PCRE als zu groß ab.
     *
     * @return list<array{string, int}> Fundstellen mit Byte-Position
     */
    private static function occurrences(GlossaryEntry $entry, string $text): array {
        $pattern = '/' . self::BOUNDARY . preg_quote($entry->term, '/') . self::BOUNDARY . '/iu';
        if (preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE) === false) {
            throw self::failed();
        }

        return $matches[0];
    }

    private static function failed(): TranslationException {
        return new TranslationException('Glossar ließ sich nicht auf den Text anwenden: ' . preg_last_error_msg());
    }
}
