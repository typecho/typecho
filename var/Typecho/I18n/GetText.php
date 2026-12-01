<?php

namespace Typecho\I18n;

/*
   Copyright (c) 2003 Danilo Segan <danilo@kvota.net>.
   Copyright (c) 2005 Nico Kaiser <nico@siriux.net>

   This file is part of PHP-gettext.

   PHP-gettext is free software; you can redistribute it and/or modify
   it under the terms of the GNU General Public License as published by
   the Free Software Foundation; either version 2 of the License, or
   (at your option) any later version.

   PHP-gettext is distributed in the hope that it will be useful,
   but WITHOUT ANY WARRANTY; without even the implied warranty of
   MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
   GNU General Public License for more details.

   You should have received a copy of the GNU General Public License
   along with PHP-gettext; if not, write to the Free Software
   Foundation, Inc., 59 Temple Place, Suite 330, Boston, MA  02111-1307  USA

 */

/**
 * This file is part of PHP-gettext
 *
 * @author Danilo Segan <danilo@kvota.net>, Nico Kaiser <nico@siriux.net>
 * @category typecho
 * @package I18n
 */
class GetText
{
    //public:
    public int $error = 0; // public variable that holds error code (0 if no error)

    //private:
    private int $BYTE_ORDER = 0;        // 0: low endian, 1: big endian

    private $STREAM = null;

    private bool $short_circuit = false;

    private bool $enable_cache = false;

    private ?int $originals = null;      // offset of original table

    private ?int $translations = null;    // offset of translation table

    private ?string $pluralHeader = null;    // cache header field for plural forms

    private ?PluralForms $pluralRules = null;  // parsed plural expression

    private int $total = 0;          // total string count

    private ?array $table_originals = null;  // table for original strings (offsets)

    private ?array $table_translations = null;  // table for translated strings (offsets)

    private ?array $cache_translations = null;  // original -> translation mapping

    private ?array $cache_indexes = null;       // original -> original table index

    private ?int $fileSize = null;

    private bool $tablesLoaded = false;


    /* Methods */
    /**
     * Constructor
     *
     * @param string $file file name
     * @param boolean $enable_cache Enable or disable caching of strings (default on)
     */
    public function __construct(string $file, bool $enable_cache = true)
    {
        $this->enable_cache = $enable_cache;

        if (!is_file($file) || !is_readable($file)) {
            $this->fail();
            return;
        }

        $this->STREAM = @fopen($file, 'rb');
        $this->fileSize = filesize($file);

        if (!is_resource($this->STREAM) || false === $this->fileSize) {
            $this->fail();
            return;
        }

        $magic = $this->read(4);
        if ("\xde\x12\x04\x95" === $magic) {
            $this->BYTE_ORDER = 0;
        } elseif ("\x95\x04\x12\xde" === $magic) {
            $this->BYTE_ORDER = 1;
        } else {
            $this->fail();
            return;
        }

        // Keep accepting revisions like the original reader did.
        $revision = $this->readInt();
        $total = $this->readInt();
        $originals = $this->readInt();
        $translations = $this->readInt();

        if (null === $revision || null === $total || null === $originals || null === $translations
            || !$this->validTable($total, $originals) || !$this->validTable($total, $translations)) {
            $this->fail();
            return;
        }

        $this->total = $total;
        $this->originals = $originals;
        $this->translations = $translations;
    }

    /**
     * Translates a string
     *
     * @access public
     * @param string $string to be translated
     * @param integer|null $num found string number
     * @return string translated string (or original, if not found)
     */
    public function translate($string, ?int &$num): string
    {
        $num = -1;

        if ($this->short_circuit || !$this->loadTables()) {
            return $string;
        }

        if ($this->enable_cache) {
            // Caching enabled, get translated string from cache
            if (array_key_exists($string, $this->cache_translations)) {
                $num = $this->cache_indexes[$string];
                return $this->cache_translations[$string];
            } else {
                return $string;
            }
        } else {
            // Caching not enabled, try to find string
            $num = $this->findString($string);
            if ($num == -1) {
                return $string;
            } else {
                $translated = $this->getTranslationString($num);
                if (null === $translated) {
                    $num = -1;
                    return $string;
                }

                return $translated;
            }
        }
    }

    /**
     * Plural version of gettext
     *
     * @access public
     * @param string single
     * @param string plural
     * @param string number
     * @param integer|null $num found string number
     * @return string plural form
     */
    public function ngettext($single, $plural, $number, ?int &$num): string
    {
        $num = -1;
        $number = intval($number);
        $fallback = $number != 1 ? $plural : $single;

        if ($this->short_circuit || !$this->loadTables()) {
            return $fallback;
        }

        // this should contains all strings separated by NULLs
        $key = $single . chr(0) . $plural;

        if ($this->enable_cache) {
            if (!array_key_exists($key, $this->cache_translations)) {
                return $fallback;
            }

            $num = $this->cache_indexes[$key];
            $result = $this->cache_translations[$key];
        } else {
            $num = $this->findString($key);
            if ($num == -1) {
                return $fallback;
            }

            $result = $this->getTranslationString($num);
        }

        if (!is_string($result)) {
            $num = -1;
            return $fallback;
        }

        $select = $this->selectString($number);
        $list = explode(chr(0), $result);
        return $list[$select] ?? $fallback;
    }

    /**
     * 关闭文件句柄
     *
     * @access public
     * @return void
     */
    public function __destruct()
    {
        if (is_resource($this->STREAM)) {
            fclose($this->STREAM);
        }
    }

    /** Put the catalog into source-text fallback mode. */
    private function fail(): void
    {
        $this->error = 1;
        $this->short_circuit = true;
    }

    /** A table contains eight bytes per entry and must fit inside the file. */
    private function validTable(int $count, int $offset): bool
    {
        if ($count < 0 || $offset < 0 || null === $this->fileSize || $offset > $this->fileSize) {
            return false;
        }

        return $count <= intdiv($this->fileSize - $offset, 8);
    }

    /**
     * read an exact number of bytes
     *
     * @param int $count
     * @access private
     * @return false|string
     */
    private function read(int $count)
    {
        if ($count < 0 || !is_resource($this->STREAM)) {
            return false;
        }

        if (0 === $count) {
            return '';
        }

        $data = fread($this->STREAM, $count);
        return is_string($data) && strlen($data) === $count ? $data : false;
    }

    /**
     * Reads a 32bit Integer from the Stream
     *
     * @access private
     * @return int|null
     */
    private function readInt(): ?int
    {
        $data = $this->read(4);
        if (false === $data) {
            return null;
        }

        $end = unpack($this->BYTE_ORDER == 0 ? 'V' : 'N', $data);
        return is_array($end) && count($end) === 1 ? (int) array_shift($end) : null;
    }

    /**
     * Loads the translation tables from the MO file into the cache
     * If caching is enabled, also loads all strings into a cache
     * to speed up translation lookups
     *
     * @access private
     */
    private function loadTables(): bool
    {
        if ($this->short_circuit) {
            return false;
        }

        if ($this->tablesLoaded) {
            return true;
        }
        $this->tablesLoaded = true;

        if (null === $this->originals || null === $this->translations
            || 0 !== fseek($this->STREAM, $this->originals)) {
            $this->fail();
            return false;
        }
        $originals = $this->readIntArray($this->total * 2);

        if (null === $originals || 0 !== fseek($this->STREAM, $this->translations)) {
            $this->fail();
            return false;
        }
        $translations = $this->readIntArray($this->total * 2);

        if (null === $translations) {
            $this->fail();
            return false;
        }

        $this->table_originals = $originals;
        $this->table_translations = $translations;

        if ($this->enable_cache) {
            $this->cache_translations = [];
            $this->cache_indexes = [];
            /* read all strings, including the empty-msgid metadata header */
            for ($i = 0; $i < $this->total; $i++) {
                $original = $this->readString($originals, $i);
                $translation = $this->readString($translations, $i);

                if (null === $original || null === $translation) {
                    $this->fail();
                    return false;
                }

                $this->cache_translations[$original] = $translation;
                $this->cache_indexes[$original] = $i;
            }
        }

        return true;
    }

    /**
     * Reads an array of Integers from the Stream
     *
     * @param int $count How many elements should be read
     * @return array of Integers
     */
    private function readIntArray(int $count): ?array
    {
        if (0 === $count) {
            return [];
        }

        $data = $this->read(4 * $count);
        if (false === $data) {
            return null;
        }

        $result = unpack(($this->BYTE_ORDER == 0 ? 'V' : 'N') . $count, $data);
        return is_array($result) && count($result) === $count ? $result : null;
    }

    /**
     * Binary search for string
     *
     * @access private
     * @param string $string
     * @return int string number (offset in originals table)
     */
    private function findString(string $string): int
    {
        if ($this->short_circuit || $this->total < 1) {
            return -1;
        }

        $start = 0;
        $end = $this->total - 1;

        while ($start <= $end) {
            $half = intdiv($start + $end, 2);
            $txt = $this->getOriginalString($half);
            if (null === $txt) {
                return -1;
            }

            $cmp = strcmp($string, $txt);
            if (0 === $cmp) {
                return $half;
            }

            if ($cmp < 0) {
                $end = $half - 1;
            } else {
                $start = $half + 1;
            }
        }

        return -1;
    }

    /**
     * Returns a string from the "originals" table
     *
     * @access private
     * @param int $num Offset number of original string
     * @return string|null Requested string, or null on invalid input
     */
    private function getOriginalString(int $num): ?string
    {
        return $this->readString($this->table_originals ?? [], $num);
    }

    /**
     * Returns a string from the "translations" table
     *
     * @access private
     * @param int $num Offset number of original string
     * @return string|null Requested string, or null on invalid input
     */
    private function getTranslationString(int $num): ?string
    {
        return $this->readString($this->table_translations ?? [], $num);
    }

    /** Read one table entry after validating its offset and length. */
    private function readString(array $table, int $num): ?string
    {
        $length = $table[$num * 2 + 1] ?? null;
        $offset = $table[$num * 2 + 2] ?? null;

        if (!is_int($length) || !is_int($offset) || $length < 0 || $offset < 0
            || null === $this->fileSize || $offset > $this->fileSize
            || $length > $this->fileSize - $offset) {
            $this->fail();
            return null;
        }

        if (0 === $length) {
            return '';
        }

        if (0 !== fseek($this->STREAM, $offset)) {
            $this->fail();
            return null;
        }

        $data = $this->read($length);
        if (false === $data) {
            $this->fail();
            return null;
        }

        return $data;
    }

    /**
     * Detects which plural form to take
     *
     * @param int $n count
     * @return int array index of the right plural form
     */
    private function selectString(int $n): int
    {
        if (null === $this->pluralRules) {
            $this->pluralRules = PluralForms::parse($this->getPluralForms())
                ?: PluralForms::defaultRules();
        }

        return $this->pluralRules->select($n);
    }

    /**
     * Get possible plural forms from MO header
     *
     * @access private
     * @return string plural form header
     */
    private function getPluralForms(): string
    {
        if (!$this->loadTables()) {
            return 'nplurals=2; plural=n == 1 ? 0 : 1;';
        }

        // cache header field for plural forms
        if (!is_string($this->pluralHeader)) {
            if ($this->enable_cache) {
                $header = $this->cache_translations[''] ?? null;
            } else {
                $num = $this->findString('');
                $header = $num < 0 ? null : $this->getTranslationString($num);
            }

            $expr = null;
            if (is_string($header)) {
                foreach (preg_split('/\r\n|\n|\r/', $header) as $line) {
                    if (preg_match('/^Plural-Forms\s*:\s*(.*?)\s*$/i', $line, $regs)) {
                        $expr = $regs[1];
                        break;
                    }
                }
            }

            $this->pluralHeader = $expr ?? 'nplurals=2; plural=n == 1 ? 0 : 1;';
        }
        return $this->pluralHeader;
    }
}
