<?php
/*
 * Created on   : Sat Dec 26 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : QuotaExceededException.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

declare(strict_types=1);

namespace TranslationToolkit\Exceptions;

/**
 * Das Zeichenkontingent beim Anbieter ist verbraucht. Schlüssel und Anfrage sind in Ordnung, auch
 * wenn der Anbieter dafür HTTP 403 verwendet (Azure).
 */
class QuotaExceededException extends TranslationException {}
