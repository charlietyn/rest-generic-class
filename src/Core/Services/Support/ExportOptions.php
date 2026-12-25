<?php

namespace Ronu\RestGenericClass\Core\Services\Support;

use Symfony\Component\HttpKernel\Exception\HttpException;

/** The view and the file name of an export: both may come from the client. */
class ExportOptions
{
    /** The formats Laravel Excel can write, without its HTML and PDF ones. */
    public const SPREADSHEETS = ['xlsx', 'xls', 'ods', 'csv', 'tsv'];

    private const MAX_NAME = 150;

    /** The Blade view, one of `export.templates`: any other view of the project could be rendered. */
    public static function template(mixed $template): string
    {
        $template ??= 'pdf';
        if (!is_string($template) || !in_array($template, (array) config('rest-generic-class.export.templates', ['pdf']), true)) {
            throw new HttpException(400, 'template: this view is not declared in export.templates.');
        }

        return $template;
    }

    /**
     * A plain file name with one of `$extensions`; the first one is added to a name without any of them.
     * The extension also decides the format Laravel Excel writes.
     *
     * @param string[] $extensions
     */
    public static function filename(mixed $filename, string $default, array $extensions): string
    {
        $name = is_string($filename) ? basename(str_replace('\\', '/', $filename)) : '';
        $name = trim((string) preg_replace('/[^\p{L}\p{M}\p{N}_. -]+/u', '_', $name), ' .');
        if ($name === '') {
            return $default;
        }

        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $stem = in_array($extension, $extensions, true)
            ? rtrim(substr($name, 0, -strlen($extension) - 1), ' .')
            : $name;
        $extension = in_array($extension, $extensions, true) ? $extension : $extensions[0];

        return $stem === '' ? $default : mb_substr($stem, 0, self::MAX_NAME) . ".{$extension}";
    }
}
