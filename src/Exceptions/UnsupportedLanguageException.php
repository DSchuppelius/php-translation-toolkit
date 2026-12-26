<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : UnsupportedLanguageException.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace TranslationToolkit\Exceptions;

/**
 * Der Provider übersetzt nicht in die verlangte Zielsprache; es ging keine Anfrage hinaus.
 */
class UnsupportedLanguageException extends TranslationException {}
