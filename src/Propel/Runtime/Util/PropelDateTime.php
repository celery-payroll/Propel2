<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Propel\Runtime\Util;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Exception;
use InvalidArgumentException;
use Propel\Runtime\Exception\PropelException;

/**
 * DateTime subclass which supports serialization.
 *
 * @author Alan Pinstein
 * @author Soenke Ruempler
 * @author Hans Lellelid
 */
class PropelDateTime extends DateTime
{
    /**
     * A string representation of the date, for serialization.
     *
     * @var string
     */
    private $dateString;

    /**
     * A string representation of the time zone, for serialization.
     *
     * @var string
     */
    private $tzString;

    /**
     * @param mixed $value
     *
     * @return bool
     */
    protected static function isTimestamp($value): bool
    {
        if (!is_numeric($value)) {
            return false;
        }
        if (strlen((string)$value) === 8) {
            return false;
        }

        $stamp = strtotime((string)$value);
        if ($stamp === false) {
            return true;
        }

        $month = (int)date('m', (int)$value);
        $day = (int)date('d', (int)$value);
        $year = (int)date('Y', (int)$value);

        return checkdate($month, $day, $year);
    }

    /**
     * Creates a new DateTime object with milliseconds resolution.
     *
     * Usually `new \Datetime()` does not contain milliseconds so you need a method like this.
     *
     * @param string|null $time Optional, in seconds. Floating point allowed.
     * @param string $dateTimeClass Optional, class name of the created object.
     *
     * @throws \InvalidArgumentException
     *
     * @return \DateTimeInterface An instance of $dateTimeClass
     */
    public static function createHighPrecision(?string $time = null, string $dateTimeClass = 'DateTime'): DateTimeInterface
    {
        if (!is_a($dateTimeClass, DateTime::class, true) && !is_a($dateTimeClass, DateTimeImmutable::class, true)) {
            throw new InvalidArgumentException('`' . $dateTimeClass . '` needs to be an instance of DateTime or DateTimeImmutable');
        }

        $dateTime = $dateTimeClass::createFromFormat('U.u', $time ?: self::getMicrotime());
        if ($dateTime === false) {
            throw new InvalidArgumentException('Cannot create a datetime object from `' . $time . '`');
        }

        $dateTime = $dateTime->setTimeZone(new DateTimeZone(date_default_timezone_get()));

        return $dateTime;
    }

    /**
     * Format the output of microtime(true) making sure that the decimal point separator is always ".", ignoring
     * what is set with the current locale. Otherwise, self::createHighPrecision would return false.
     *
     * @param float $mtime Time in milliseconds.
     *
     * @return string
     */
    public static function formatMicrotime(float $mtime): string
    {
        return number_format($mtime, 6, '.', '');
    }

    /**
     * Get the current microtime with milliseconds.
     *
     * @return string
     */
    public static function getMicrotime(): string
    {
        $mtime = microtime(true);

        return self::formatMicrotime($mtime);
    }

    /**
     * Factory method to get a DateTime object from a temporal input
     *
     * @param mixed $value The value to convert (can be a string, a timestamp, or another DateTime)
     * @param \DateTimeZone|null $timeZone (optional) timezone
     * @param string $dateTimeClass The class of the object to create, defaults to DateTime
     *
     * @throws \Propel\Runtime\Exception\PropelException
     *
     * @return mixed|null An instance of $dateTimeClass
     */
    public static function newInstance($value, ?DateTimeZone $timeZone = null, string $dateTimeClass = 'DateTime')
    {
        if ($value instanceof DateTimeInterface) {
            // Celery: Clone and normalize to America/Curacao instead of returning the original
            // object. This ensures all DateTimeInterface values entering the ORM are converted
            // to the application's canonical timezone before storage.
            // DateTime and DateTimeImmutable are the only DateTimeInterface implementations.
            /** @var \DateTime|\DateTimeImmutable $objDateTime */
            $objDateTime = clone $value;

            return $objDateTime->setTimezone(new DateTimeZone('America/Curacao'));
        }
        if ($value === false || $value === null || $value === '') {
            // '' is seen as NULL for temporal objects
            // because DateTime('') == DateTime('now') -- which is unexpected
            return null;
        }

        try {
            $dateTimeObject = static::createDateTime($value, $timeZone, $dateTimeClass);
        } catch (Exception $e) {
            $value = var_export($value, true);

            throw new PropelException('Error parsing date/time value `' . $value . '`: ' . $e->getMessage(), 0, $e);
        }

        return $dateTimeObject;
    }

    /**
     * @param mixed $value
     * @param \DateTimeZone|null $timeZone
     * @param string $dateTimeClass
     *
     * @throws \Exception
     *
     * @return mixed
     */
    protected static function createDateTime($value, ?DateTimeZone $timeZone = null, string $dateTimeClass = 'DateTime')
    {
        if (static::isTimestamp($value)) { // if it's a unix timestamp
            $format = 'U';
            if (strpos($value, '.')) {
                //with milliseconds
                $format = 'U.u';
            }

            // Celery: Changed from UTC to America/Curacao for both createFromFormat and
            // setTimeZone. Timestamps are interpreted and stored in the application's
            // canonical timezone rather than UTC.
            $dateTimeObject = DateTime::createFromFormat($format, $value, new DateTimeZone('America/Curacao'));
            if ($dateTimeObject === false) {
                throw new Exception(sprintf('Cannot create DateTime from format `%s`', $format));
            }

            // timezone must be explicitly specified and then changed
            // because of a DateTime bug: http://bugs.php.net/bug.php?id=43003
            $dateTimeObject->setTimeZone(new DateTimeZone('America/Curacao'));
        } else {
            if ($timeZone === null) {
                // stupid DateTime constructor signature
                $dateTimeObject = new $dateTimeClass($value);
            } else {
                $dateTimeObject = new $dateTimeClass($value, $timeZone);
            }
        }

        return $dateTimeObject;
    }

    /**
     * PHP "magic" function called when object is serialized.
     * Sets an internal property with the date string and returns properties
     * of class that should be serialized.
     *
     * @return array<string>
     */
    public function __sleep(): array
    {
        // We need to use a string without a time zone, due to
        // PHP bug: http://bugs.php.net/bug.php?id=40743
        $this->dateString = $this->format('Y-m-d H:i:s');
        $this->tzString = $this->getTimeZone()->getName();

        return ['dateString', 'tzString'];
    }

    /**
     * PHP "magic" function called when object is restored from serialized state.
     * Calls DateTime constructor with previously stored string value of date.
     *
     * @return void
     */
    public function __wakeup(): void
    {
        // @TODO I don't think we can call the constructor from within this method
        parent::__construct($this->dateString, new DateTimeZone($this->tzString));
    }
}
