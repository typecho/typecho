<?php

/** Build canonical GNU MO fixtures without committing binary files. */
final class MoBuilder
{
    public static function build(array $map, string $header = '', bool $bigEndian = false): string
    {
        if ('' !== $header) {
            $map = ['' => $header] + $map;
        }

        uksort($map, 'strcmp');
        $count = count($map);
        $endian = $bigEndian ? 'N' : 'V';
        $originalBase = 28 + $count * 16;
        $originals = '';
        $translations = '';
        $originalTable = '';
        $translationTable = '';
        $offset = $originalBase;

        foreach ($map as $original => $translation) {
            $original = (string) $original;
            $originalTable .= pack($endian . '2', strlen($original), $offset);
            $originals .= $original . "\0";
            $offset += strlen($original) + 1;
        }

        foreach ($map as $translation) {
            $translation = (string) $translation;
            $translationTable .= pack($endian . '2', strlen($translation), $offset);
            $translations .= $translation . "\0";
            $offset += strlen($translation) + 1;
        }

        return pack($endian, 0x950412de)
            . pack($endian . '6', 0, $count, 28, 28 + $count * 8, 0, 0)
            . $originalTable
            . $translationTable
            . $originals
            . $translations;
    }

    public static function write(array $map, string $header = '', bool $bigEndian = false): string
    {
        $file = tempnam(sys_get_temp_dir(), 'typecho-mo-');
        file_put_contents($file, self::build($map, $header, $bigEndian));
        return $file;
    }
}
