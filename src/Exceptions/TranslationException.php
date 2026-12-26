<?php
/*
 * Created on   : Sat Aug 15 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : TranslationException.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace TranslationToolkit\Exceptions;

use RuntimeException;
use TranslationToolkit\Entities\TranslationResult;

/**
 * Fehler bei Konfiguration, Transport oder Provider-Antwort einer Übersetzung.
 */
class TranslationException extends RuntimeException {
    /** @var list<TranslationResult> */
    private array $partialResults = [];

    /**
     * Übersetzungen, die vor dem Fehler schon vorlagen und beim Anbieter abgerechnet sind: die
     * gelungenen Teilstapel, in Eingabereihenfolge ab dem ersten Text. Jedes Ergebnis nennt seinen
     * Quelltext.
     *
     * @return list<TranslationResult>
     */
    public function getPartialResults(): array {
        return $this->partialResults;
    }

    /** @param list<TranslationResult> $results */
    public function withPartialResults(array $results): static {
        $this->partialResults = $results;

        return $this;
    }
}
