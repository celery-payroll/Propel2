<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Propel\Generator\Behavior\CeleryDateTime;

use Propel\Generator\Model\Behavior;
use Propel\Generator\Model\Column;
use Propel\Generator\Model\PropelTypes;
use Propel\Generator\Util\PhpParser;

/**
 * Celery-specific behavior that overrides generated getters and setters for temporal columns.
 *
 * Key differences from default Propel temporal handling:
 * - DATE columns skip timezone conversion entirely (dates are timezone-agnostic).
 * - TIME columns skip timezone conversion entirely (stand-alone times are timezone-agnostic).
 * - DATETIME/TIMESTAMP columns are stored and interpreted in America/Curacao timezone.
 * - Getters support a 'carbon' format string to return a Carbon instance.
 * - Getters reject strftime-style '%' formats (only PHP date() formats allowed).
 * - '0000-00-00' (DATE) and '0000-00-00 00:00:00' (DATETIME, TIMESTAMP) values are treated as null.
 */
class CeleryDateTimeBehavior extends Behavior
{
    /**
     * @param string $script
     *
     * @return void
     */
    public function objectFilter(string &$script): void
    {
        $table = $this->getTable();
        foreach ($table->getColumns() as $column) {
            if (!$this->isTemporal($column)) {
                continue;
            }
            $phpName = $column->getPhpName();
            $newContent = $this->getNewGetterContent($column);
            $parser = new PhpParser($script, true);
            $parser->replaceMethod("get{$phpName}", $newContent);
            $script = $parser->getCode();

            $newContent = $this->getNewSetterContent($column);
            $parser = new PhpParser($script, true);
            $parser->replaceMethod("set{$phpName}", $newContent);
            $script = $parser->getCode();
        }
    }

    /**
     * @param \Propel\Generator\Model\Column $column
     *
     * @return string
     */
    public function getNewGetterContent(Column $column): string
    {
        $columnName = $column->getName();
        $phpName = $column->getPhpName();
        $columnType = $column->getType();
        $isDate = $columnType === PropelTypes::DATE;
        $isTime = $columnType === PropelTypes::TIME;

        if ($isDate) {
            $comment = "Custom Date getter for {$columnName} (no timezone conversion)";
            $timezoneConversion = "\$dt = clone \$this->{$columnName};";
            $columnNullValue = "'0000-00-00'";
            $defaultFormat = "'Y-m-d'";
            $errorMsg = 'date';
        } elseif ($isTime) {
            $comment = "Custom Time getter for {$columnName} (no timezone conversion)";
            $timezoneConversion = "\$dt = clone \$this->{$columnName};";
            $columnNullValue = 'null';
            $defaultFormat = "'H:i:s'";
            $errorMsg = 'time';
        } else {
            $comment = "Custom DateTime getter for {$columnName}";
            $timezoneConversion = "\$dt = new \DateTime((\$this->{$columnName}->format('Y-m-d H:i:s')), new \DateTimeZone('America/Curacao'));\n            \$dt->setTimeZone(new \\DateTimeZone(date_default_timezone_get()));";
            $columnNullValue = "'0000-00-00 00:00:00'";
            $defaultFormat = "'Y-m-d H:i:s'";
            $errorMsg = 'datetime';
        }

        return <<<PHP

    /**
     * {$comment}
     */
    public function get{$phpName}(?string \$format = {$defaultFormat})
    {
        if (\$this->{$columnName} === null) {
            return null;
        }

        if (\$this->{$columnName} === {$columnNullValue}) {
            // Treat the database zero-sentinel as null — the column has no meaningful value.
            return null;
        }

        try {
            {$timezoneConversion}
        } catch (\Exception \$x) {
            throw new \Propel\Runtime\Exception\PropelException("Could not convert internal {$errorMsg} value: " . var_export(\$this->{$columnName}, true), 0, \$x);
        }

        if (\$format === null) {
            return \$dt;
        }

        if (\$format === 'carbon') {
            try {
                return new \Carbon\Carbon(\$dt);
            } catch (\Exception \$x) {
                throw new \Propel\Runtime\Exception\PropelException("Carbon conversion failed for: " . var_export(\$this->{$columnName}, true), 0, \$x);
            }
        }

        if (strpos(\$format, '%') !== false) {
            throw new \Propel\Runtime\Exception\PropelException("strftime format is not supported. Use a date() format.");
        }

        return \$dt->format(\$format);
    }

PHP;
    }

    /**
     * Determines if the given column is of a temporal type.
     *
     * This method checks the type of the specified column to determine if it is one of the
     * temporal data types: DATE, DATETIME, TIME, or TIMESTAMP.
     *
     * @param \Propel\Generator\Model\Column $column The column to check.
     *
     * @return bool True if the column is temporal, false otherwise.
     */
    protected function isTemporal(Column $column): bool
    {
        $type = $column->getType();

        return (
            $type === PropelTypes::DATE
            || $type === PropelTypes::DATETIME
            || $type === PropelTypes::TIME
            || $type === PropelTypes::TIMESTAMP
        );
    }

    /**
     * @param \Propel\Generator\Model\Column $column
     *
     * @return string
     */
    public function getNewSetterContent(Column $column): string
    {
        $clo = $column->getLowercasedName();
        $orNull = $column->isNotNull() ? '' : '|null';
        $columnName = $column->getName();
        $columnType = $column->getType();
        $phpName = $column->getPhpName();
        $format = $this->getFormat($column);
        $isDate = $columnType === PropelTypes::DATE;
        $isTime = $columnType === PropelTypes::TIME;

        if ($isDate) {
            $comment = "Sets the value of [$clo] column to a normalized version of the date value specified (no timezone conversion).";
            $dateTimeConversion = <<<'PHP'
if ($v instanceof \DateTimeInterface) {
            $v = $v->format('Y-m-d');
        }

PHP;
            $timezoneArg = 'null';
        } elseif ($isTime) {
            $comment = "Sets the value of [$clo] column to a normalized version of the time value specified (no timezone conversion).";
            $dateTimeConversion = <<<'PHP'
if ($v instanceof \DateTimeInterface) {
            $v = $v->format('H:i:s.u');
        }

PHP;
            $timezoneArg = 'null';
        } else {
            $comment = "Sets the value of [$clo] column to a normalized version of the date/time value specified.";

            // Anchor naive strings to the runtime timezone so the Curaçao conversion below shifts the wall-clock
            // from the runtime timezone to America/Curacao. Without this wrap, strings would be treated as
            // already-Curacao time. Numeric Unix timestamps bypass this branch inside PropelDateTime::newInstance()
            // and anchor directly to Curaçao — correct, since timestamps are timezone-agnostic.
            $dateTimeConversion = <<<'PHP'
if (!$v instanceof \DateTimeInterface) {
            $v = PropelDateTime::newInstance($v, new \DateTimeZone(date_default_timezone_get()), 'DateTime');
        }

PHP;

            $timezoneArg = "new \\DateTimeZone('America/Curacao')";
        }

        return <<<PHP


    /**
     * {$comment}
     * {$column->getDescription()}
     * @param string|integer|\DateTimeInterface{$orNull} \$v string, integer (timestamp), or \DateTimeInterface value.
     *               Empty strings are treated as NULL.
     * @return \$this The current object (for fluent API support)
     */
    public function set{$phpName}(\$v)
    {
        {$dateTimeConversion}
        \$dt = PropelDateTime::newInstance(\$v, {$timezoneArg}, 'DateTime');
        if (\$this->{$columnName} !== null || \$dt !== null) {
            if (\$this->{$columnName} === null || \$dt === null || \$dt->format("{$format}") !== \$this->{$columnName}->format("{$format}")) {
                \$this->{$columnName} = \$dt === null ? null : clone \$dt;
                \$this->modifiedColumns[{$column->getFQConstantName()}] = true;
            }
        } // if either are not null

        return \$this;
    }
PHP;
    }

    /**
     * @param \Propel\Generator\Model\Column $column
     *
     * @return string
     */
    protected function getFormat(Column $column): string
    {
        switch ($column->getType()) {
            case 'DATE':
                $format = 'Y-m-d';

                break;
            case 'TIME':
                $format = 'H:i:s.u';

                break;
            default:
                $format = 'Y-m-d H:i:s.u';
        }

        return $format;
    }
}
