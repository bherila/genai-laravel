<?php

namespace Bherila\GenAiLaravel\FileConversion;

use PhpOffice\PhpSpreadsheet\DefinedName;
use PhpOffice\PhpSpreadsheet\Shared\StringHelper;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * A workbook that knows at once when a defined name does not exist.
 *
 * PhpSpreadsheet walks every defined name to look one up, and looks up plain
 * cell references too while it calculates a formula. A workbook with thousands
 * of names and a formula on every row then spends its whole time limit on
 * searches that find nothing. Every name is kept, and a name that may exist is
 * still resolved by PhpSpreadsheet.
 *
 * @internal
 */
final class IndexedNamesSpreadsheet extends Spreadsheet
{
    /** @var array<string, true> Every name ever added, in capitals, without its sheet. */
    private array $names = [];

    public function addDefinedName(DefinedName $definedName): void
    {
        $this->names[StringHelper::strToUpper($definedName->getName())] = true;

        parent::addDefinedName($definedName);
    }

    public function getDefinedName(string $definedName, ?Worksheet $worksheet = null): ?DefinedName
    {
        $name = StringHelper::strToUpper($definedName);
        $withoutSheet = (string) preg_replace('/^.*!/', '', $name);

        return isset($this->names[$name]) || isset($this->names[$withoutSheet])
            ? parent::getDefinedName($definedName, $worksheet)
            : null;
    }
}
