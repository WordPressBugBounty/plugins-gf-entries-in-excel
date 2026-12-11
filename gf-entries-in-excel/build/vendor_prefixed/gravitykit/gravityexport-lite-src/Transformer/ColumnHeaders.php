<?php

namespace GFExcel\Transformer;

use GFExcel\Field\FieldInterface;
use GFExcel\Field\RepeaterField;
use GFExcel\Values\BaseValue;

/**
 * Builds the header row of an export.
 *
 * @since 2.8.0
 */
final class ColumnHeaders
{
    /**
     * Returns the headers of the fields' columns, in column order.
     *
     * A column from a Repeater gets a number when another column already has its header, such as
     * "Name (First) 2" when two Repeaters hold a Name field. Every other column keeps its header, even when
     * it repeats one, so a Repeater column never takes a header from a form field. Blank headers stay blank.
     *
     * @since 2.8.0
     *
     * @param FieldInterface[] $fields The field transformers, in export order.
     *
     * @return array The headers, value objects unless a field returned plain text.
     */
    public static function fromFields(array $fields): array
    {
        [$columns, $repeater_columns] = self::collect($fields);

        return self::number($columns, $repeater_columns);
    }

    /**
     * Returns the headers of the fields' columns as they are, and the ones that come from a Repeater.
     *
     * Every header is kept in its place, also one that is not a value object, so each still lines up with
     * its cells.
     *
     * @since 2.8.0
     *
     * @param FieldInterface[] $fields The field transformers, in export order.
     *
     * @return array{0: array, 1: array} All headers in column order, and the Repeater ones keyed by column.
     */
    public static function collect(array $fields): array
    {
        $columns = [];
        $repeater_columns = [];

        foreach ($fields as $field) {
            foreach ($field->getColumns() as $column) {
                if ($field instanceof RepeaterField) {
                    $repeater_columns[count($columns)] = $column;
                }

                $columns[] = $column;
            }
        }

        return [$columns, $repeater_columns];
    }

    /**
     * Numbers the headers of Repeater columns that repeat another column's header.
     *
     * Runs on the exported columns, so a column a filter removed or added counts as removed or added.
     *
     * @since 2.8.0
     *
     * A plain text header has nothing to follow it by, so it counts as a Repeater one only while it is still
     * in its place.
     *
     * @param array $columns          The headers, in column order.
     * @param array $repeater_columns The headers from {@see collect()} that come from a Repeater.
     *
     * @return array The headers, the numbered ones replaced.
     */
    public static function number(array $columns, array $repeater_columns): array
    {
        $is_repeater = [];
        foreach ($repeater_columns as $column) {
            if ($column instanceof BaseValue) {
                $is_repeater[spl_object_id($column)] = true;
            }
        }

        $headers = [];
        $from_repeater = [];

        foreach ($columns as $index => $column) {
            $headers[$index] = (string) ($column instanceof BaseValue ? $column->getValue() : $column);

            $is_from_repeater = $column instanceof BaseValue
                ? isset($is_repeater[spl_object_id($column)])
                : ($repeater_columns[$index] ?? null) === $column;

            if ($is_from_repeater) {
                $from_repeater[$index] = true;
            }
        }

        // A new header must not match any column's header, and the other columns' headers are already used.
        $taken = array_fill_keys($headers, true);
        $used = array_fill_keys(array_diff_key($headers, $from_repeater), true);
        $format = self::getNumberFormat();

        foreach (array_keys($from_repeater) as $index) {
            $header = $headers[$index];

            if ('' === trim($header)) {
                continue;
            }

            if (!isset($used[$header])) {
                $used[$header] = true;

                continue;
            }

            $number = 2;
            do {
                $unique = strtr($format, ['[header]' => $header, '[number]' => (string) $number++]);
            } while (isset($taken[$unique]));

            $taken[$unique] = true;
            $columns[$index] = $columns[$index] instanceof BaseValue ? $columns[$index]->withValue($unique) : $unique;
        }

        return $columns;
    }

    /**
     * Returns the format of a numbered header, such as "City 2".
     *
     * @since 2.8.0
     *
     * @return string The format, with both placeholders.
     */
    private static function getNumberFormat(): string
    {
        /*
         * translators: The header of an export column that repeats another column's header, such as "City 2".
         * Placeholders in [brackets] are replaced and must not be translated.
         */
        $format = (string) __('[header] [number]', 'gk-gravityexport-lite');

        // Without both placeholders every number gives the same header, and numbering would never end.
        if (false === strpos($format, '[header]') || false === strpos($format, '[number]')) {
            return '[header] [number]';
        }

        return $format;
    }
}
