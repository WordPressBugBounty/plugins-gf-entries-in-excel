<?php

namespace GFExcel\Field;

use GFExcel\Transformer\Transformer;
use GFExcel\Values\BaseValue;

/**
 * A Field for the Transformer for `repeater` fields.
 * @since 1.7.0
 */
class RepeaterField extends SeparableField implements RowsInterface
{
    /**
     * A Transformer instance.
     * @since 1.7.0
     * @var Transformer
     */
    private $transformer;

    /**
     * The GF_Field instance for the Repeater
     * @since 1.7.0
     * @var \GF_Field_Repeater
     */
    protected $field;

    /**
     * How many repeaters this repeater sits inside: 0 for a repeater on the form itself.
     * @since 2.7.6
     * @var int
     */
    private $depth = 0;

    /**
     * @inheritdoc
     * @since 1.7.0
     */
    public function __construct(\GF_Field $field)
    {
        parent::__construct($field);
        $this->transformer = new Transformer();
    }

    /**
     * @inheritdoc
     * Maps all subfields `getColumns` calls to the repeater subfields.
     * @since 1.7.0
     * @since 2.8.0 A sub-field with several inputs or columns names itself in each header, such as "Name (First)".
     */
    public function getColumns()
    {
        $columns = array_map(static function (FieldInterface $field): array {
            return $field->getColumns();
        }, $this->getSubFields());

        return array_values(array_merge([], ...$columns));
    }

    /**
     * @inheritDoc
     *
     * Every row holds exactly one cell per column. A sub-field that returns fewer cells (an empty nested
     * repeater, a hidden input) is padded, so the values after it stay under their own headers.
     *
     * @since 1.8.0
     * @since 2.7.6 Rows keep their column positions; row index gaps and non-array values are handled.
     */
    public function getRows(?array $entry = null): array
    {
        return array_map(static function (array $parts): array {
            return array_column($parts, 'cell');
        }, $this->getRowParts($entry));
    }

    /**
     * Returns every repeater row as one part per column: the cell, and whether it holds a value.
     *
     * @since 2.7.6
     *
     * @param array|null $entry The entry, or a row of the parent repeater.
     *
     * @return array<int, array{cell: BaseValue, filled: bool, value?: bool}>[] The rows; `value` marks a
     *                                                                       sub-field's own value, not a nested
     *                                                                       repeater's joined cell.
     */
    private function getRowParts(?array $entry): array
    {
        $items = $entry[$this->field->id] ?? [];
        if (!is_array($items)) {
            return [];
        }

        $fields = $this->getSubFields();
        $rows = [];

        // Row indexes are not always contiguous, so iterate the rows as they are.
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $row = [];
            foreach ($fields as $field) {
                // A nested repeater says which of its columns hold values, so an empty "[]" group is not one.
                if ($field instanceof self) {
                    foreach ($field->joinColumns($field->getRowParts($item)) as $part) {
                        $row[] = $part;
                    }

                    continue;
                }

                foreach ($this->fitCells($field->getCells($item), count($field->getColumns())) as $cell) {
                    $row[] = ['cell' => $cell, 'filled' => '' !== (string) $cell->getValue(), 'value' => true];
                }
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Returns the transformers for the repeater's sub-fields.
     *
     * @since 2.7.6
     * @since 2.8.0 Sub-fields are told they sit in a repeater, so their input headers name the field, and whether
     *            its cells are importable.
     *
     * @return FieldInterface[] The sub-field transformers.
     */
    private function getSubFields(): array
    {
        return array_map(function (\GF_Field $gf_field): FieldInterface {
            $field = $this->transformer->transform($gf_field);
            if ($field instanceof self) {
                $field->depth = $this->depth + 1;
            } elseif ($field instanceof AbstractField) {
                $field->inRepeater = true;
            }

            if ($field instanceof SeparableField) {
                $field->importable = $this->isImportable();
            }

            return $field;
        }, $this->getExportedGfFields());
    }

    /**
     * Returns the repeater's sub-fields that get a column.
     *
     * Display-only and HTML fields store nothing, so they are left out. A Section is kept for its own field
     * class, which adds a column only when Section export is turned on.
     *
     * @since 2.7.8
     *
     * @return \GF_Field[] The sub-fields.
     */
    private function getExportedGfFields(): array
    {
        return array_values(array_filter((array) $this->field->fields, static function ($field): bool {
            if (!$field instanceof \GF_Field) {
                return false;
            }

            $type = $field->type ?? '';

            if ('html' === $type) {
                return false;
            }

            return 'section' === $type || !($field->displayOnly ?? false);
        }));
    }

    /**
     * Pads or trims a sub-field's cells to its column count.
     *
     * @since 2.7.6
     *
     * @param BaseValue[] $cells The cells the sub-field returned.
     * @param int $count The number of columns the sub-field has.
     *
     * @return BaseValue[] Exactly `$count` cells.
     */
    private function fitCells(array $cells, int $count): array
    {
        $cells = array_slice(array_values($cells), 0, $count);

        if (count($cells) < $count) {
            $cells = array_merge($cells, $this->wrap(array_fill(0, $count - count($cells), '')));
        }

        return $cells;
    }

    /**
     * Joins each column's values across the rows into one cell.
     *
     * Rows are separated by "---". A nested repeater's items share one cell of their parent's row and are
     * separated by ", "; from the second nested level on, each group is wrapped in brackets, so
     * `[a, b], []` tells which parent item each value belongs to.
     *
     * @since 2.7.6
     *
     * @param array<int, array{cell: BaseValue, filled: bool, value?: bool}>[] $rows The rows from {@see getRowParts()}.
     *
     * @return array{cell: BaseValue, filled: bool}[] One part per column.
     */
    private function joinColumns(array $rows): array
    {
        $columns = array_fill(0, count($this->getColumns()), []);
        foreach ($rows as $row) {
            foreach ($row as $key => $part) {
                $columns[$key][] = $part;
            }
        }

        $glue = $this->getGlue();

        return array_map(function (array $parts) use ($glue): array {
            $filled = in_array(true, array_column($parts, 'filled'), true);

            // Keep empty values so the Nth value in every column belongs to the same row.
            $value = $filled ? implode($glue, array_map(function (array $part) use ($glue): string {
                $value = (string) $part['cell']->getValue();

                return !empty($part['value']) && $this->escapes($glue) ? $this->escape($value) : $value;
            }, $parts)) : '';

            if ($this->depth > 1) {
                $value = '[' . $value . ']';
            }

            return ['cell' => $this->wrap([$value])[0], 'filled' => $filled];
        }, $columns);
    }

    /**
     * Returns the separator between this Repeater's values in one export cell.
     *
     * @since 2.8.0
     *
     * @return string The separator.
     */
    private function getGlue(): string
    {
        /**
         * Modifies the separator between a Repeater field's values in one export cell.
         *
         * Used when an export puts all of a Repeater's rows in one cell (without GravityExport's "Multiple
         * Rows"). For a Repeater on the form it separates the rows, by default with a line holding `---`. For a
         * Repeater inside another Repeater it separates that nested Repeater's items inside one row of its
         * parent, by default with a comma and a space; before 2.7.6 that was also a line holding `---`.
         * The field ID in the hook name is the Repeater's own, so a nested Repeater can get its own separator.
         *
         * @filter gfexcel_field_repeater_implode
         *
         * @since 1.7.0
         *
         * @param string $glue The separator: `"\n---\n"` for a Repeater on the form, a comma and a space for a
         *                     Repeater inside another Repeater.
         */
        return gf_apply_filters([
            'gfexcel_field_repeater_implode',
            $this->field->formId,
            $this->field->id,
        ], $this->getDefaultGlue());
    }

    /**
     * Returns the separator a Repeater at this depth uses between its values when the filter does not change it.
     *
     * @since 2.8.0
     *
     * @return string A line holding `---` on the form, a comma and a space inside another Repeater.
     */
    private function getDefaultGlue(): string
    {
        return $this->depth > 0 ? ', ' : "\n---\n";
    }

    /**
     * Whether values are escaped: only for an importable form, and only with the default separator, since an
     * import cannot read a custom one.
     *
     * @since 2.8.0
     *
     * @param string $glue The separator in use.
     *
     * @return bool
     */
    private function escapes(string $glue): bool
    {
        return $glue === $this->getDefaultGlue() && $this->isImportable();
    }

    /**
     * Escapes a value so a separator inside it is not read as one: a backslash becomes `\\`, a line holding
     * only `---` becomes `\---`, and inside a nested Repeater `, ` becomes `\, `.
     *
     * @since 2.8.0
     *
     * @param string $value The value.
     *
     * @return string The escaped value.
     */
    private function escape(string $value): string
    {
        $value = str_replace('\\', '\\\\', $value);

        // Any of \r\n, \n or \r ends a line, as an import reads it.
        $value = (string) preg_replace('/(?:^|(?<=[\r\n]))---(?=[\r\n]|$)/D', '\\---', $value);

        return $this->depth > 0 ? str_replace(', ', '\\, ', $value) : $value;
    }

    /**
     * @inheritdoc
     * Maps all subfields `getCells` calls to the repeater subfields with an amended $entry.
     * @since 1.7.0
     * @since 2.7.6 A repeater with one row returns its sub-fields' own cells, so numbers and prices keep their type.
     */
    public function getCells($entry)
    {
        $rows = $this->getRowParts($entry);

        if (1 === count($rows)) {
            // A single row keeps each value's own cell, so numbers and prices keep their type; text that
            // holds a separator is escaped as in a joined cell.
            $escape = $this->escapes($this->getGlue());

            return array_map(function (array $part) use ($escape) {
                $value = $part['cell']->getValue();

                if (!$escape || empty($part['value']) || !is_string($value) || $this->escape($value) === $value) {
                    return $part['cell'];
                }

                // The sub-field's own cell keeps its field, type and filters.
                return $part['cell']->withValue($this->escape($value));
            }, $rows[0]);
        }

        return array_column($this->joinColumns($rows), 'cell');
    }
}
