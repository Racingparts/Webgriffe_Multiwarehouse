<?php

require __DIR__ . '/../app/code/community/Webgriffe/Multiwarehouse/Model/Delivery/Calendar.php';
require __DIR__ . '/../app/code/community/Webgriffe/Multiwarehouse/Model/Delivery/Estimate.php';
class Mage
{
    public static function getModel($alias)
    {
        if ($alias !== 'wgmulti/delivery_calendar') {
            throw new RuntimeException('Unexpected dependency.');
        }
        return new Webgriffe_Multiwarehouse_Model_Delivery_Calendar();
    }
}
$checks = 0;
function check($actual, $expected, $label)
{
    global $checks;
    ++$checks;
    if ($actual !== $expected) {
        throw new RuntimeException($label . ': ' . json_encode($actual));
    }
}
$calendar = new Webgriffe_Multiwarehouse_Model_Delivery_Calendar();
foreach (array(array(0, 0), array('5', '7'), array(1, 365)) as $valid) {
    check($calendar->validateInterval(...$valid), true, 'Valid interval');
}
foreach (array(array(7, 5), array(null, 7), array('', 0), array(-1, 5), array(1.5, 7), array(0, 366), array(array(), 2)) as $invalid) {
    check($calendar->validateInterval(...$invalid), false, 'Invalid interval');
}
check($calendar->validateInterval(null, ''), true, 'Optional blank interval');
foreach (array('24:00', '12:60', '9:00', '12:00:00') as $invalid) {
    check($calendar->validCutoff($invalid), false, 'Invalid cutoff');
}
check($calendar->validCutoff('12:00'), true, 'Valid cutoff');
check($calendar->excludedDates("2026-11-02\n2026-11-02,2026-12-25"), array('2026-11-02' => true, '2026-12-25' => true), 'Excluded dates deduplicated');
foreach (array('2026-02-30', 'tomorrow', "2026-01-01\0") as $invalid) {
    try {
        $calendar->excludedDates($invalid);
        throw new RuntimeException('Invalid exclusion accepted.');
    } catch (InvalidArgumentException $e) {
        ++$checks;
    }
}
$tz = new DateTimeZone('Europe/Budapest');
check($calendar->dates(array(1, 3), new DateTimeImmutable('2026-10-30 11:00', $tz), '12:00', array()), array('2026-11-02', '2026-11-04'), 'Weekend');
check($calendar->dates(array(1, 3), new DateTimeImmutable('2026-10-30 12:00', $tz), '12:00', array()), array('2026-11-03', '2026-11-05'), 'Cutoff inclusive');
check($calendar->dates(array(1, 1), new DateTimeImmutable('2026-10-30 11:00', $tz), '', array('2026-11-02' => true)), array('2026-11-03', '2026-11-03'), 'Excluded date');
check($calendar->dates(array(0, 0), new DateTimeImmutable('2026-10-31 11:00', $tz), '', array()), array('2026-11-02', '2026-11-02'), 'Weekend zero days');
check($calendar->dates(array(1, 1), new DateTimeImmutable('2026-03-27 11:00', $tz), '', array()), array('2026-03-30', '2026-03-30'), 'DST boundary');
check($calendar->dates(array(1, 1), new DateTimeImmutable('2026-12-31 11:00', $tz), '', array('2027-01-01' => true)), array('2027-01-04', '2027-01-04'), 'Year boundary');
$estimate = new Webgriffe_Multiwarehouse_Model_Delivery_Estimate();
check($calendar->validWeekly(null, ''), true, 'No weekly schedule');
check($calendar->validWeekly('2', '09:00'), true, 'Tuesday schedule');
check($calendar->validWeekly(array(), ''), true, 'Cleared multiselect disables schedule');
check($calendar->weeklyDays(array('5', '2', '2')), array(2, 5), 'Weekdays normalized and deduplicated');
check($calendar->weeklyDays('2,5'), array(2, 5), 'Stored weekdays parsed');
foreach (array('2,,5', '2,5,', '0,2', array('2', array('5')), array(true), 2.5) as $invalid) {
    check($calendar->weeklyDays($invalid), null, 'Invalid multiselect values');
}
check($calendar->weeklyDates(array(2, 3), new DateTimeImmutable('2026-12-01 09:00:01', $tz), '2,5', '09:00', array()), array('2026-12-08', '2026-12-09'), 'Tuesday cutoff moves to Friday, not next Tuesday');
check($calendar->weeklyDates(array(2, 3), new DateTimeImmutable('2026-12-04 09:00:01', $tz), array(5, 2), '09:00', array()), array('2026-12-10', '2026-12-11'), 'Friday cutoff wraps to Tuesday');
check($calendar->weeklyDates(array(2, 3), new DateTimeImmutable('2026-12-04 09:00:00', $tz), array(2, 5), '09:00', array()), array('2026-12-08', '2026-12-09'), 'Friday exact cutoff remains in current batch');
foreach (array(array(0, '09:00'), array(8, '09:00'), array(2, ''), array(null, '09:00'), array(2, '9:00'), array(array(), '09:00')) as $invalid) {
    check($calendar->validWeekly(...$invalid), false, 'Invalid weekly schedule');
}
$week = array('2026-12-03', '2026-12-04');
foreach (array('2026-11-30 12:00', '2026-12-01 08:59:59', '2026-12-01 09:00:00') as $time) {
    check($calendar->weeklyDates(array(2, 3), new DateTimeImmutable($time, $tz), 2, '09:00', array()), $week, 'Current Tuesday batch');
}
foreach (array('2026-12-01 09:00:01', '2026-12-02 12:00', '2026-12-05 12:00') as $time) {
    check($calendar->weeklyDates(array(2, 3), new DateTimeImmutable($time, $tz), 2, '09:00', array()), array('2026-12-10', '2026-12-11'), 'Next Tuesday batch');
}
check($calendar->weeklyDates(array(2, 3), new DateTimeImmutable('2026-03-27 12:00', $tz), 2, '09:00', array()), array('2026-04-02', '2026-04-03'), 'Weekly DST boundary');
check($calendar->weeklyDates(array(2, 3), new DateTimeImmutable('2026-12-30 12:00', $tz), 2, '09:00', array()), array('2027-01-07', '2027-01-08'), 'Weekly year boundary');
check($calendar->weeklyDates(array(2, 3), new DateTimeImmutable('2026-12-01 08:00', $tz), 2, '09:00', array('2026-12-03' => true)), array('2026-12-04', '2026-12-07'), 'Weekly excluded transit day');
check($calendar->remainingDays($week, new DateTimeImmutable('2026-11-30 12:00', $tz), array()), array(3, 4), 'Waiting days included before batch');
check($calendar->remainingDays(array('2026-12-10', '2026-12-11'), new DateTimeImmutable('2026-12-01 09:01', $tz), array()), array(7, 8), 'Waiting days included after batch');
$weeklyRow = array('qty' => 5, 'delivery_days_min' => 2, 'delivery_days_max' => 3, 'delivery_batch_day' => 2, 'delivery_batch_cutoff' => '09:00');
$now = new DateTimeImmutable('2026-12-01 09:01', $tz);
check($estimate->allocateDates(array($weeklyRow), 1, $now, '12:00', array()), array('min_days' => 7, 'max_days' => 8, 'min_date' => '2026-12-10', 'max_date' => '2026-12-11'), 'Weekly allocation and displayed waiting time');
$local = array('qty' => 1, 'delivery_days_min' => 1, 'delivery_days_max' => 2);
check($estimate->allocateDates(array($local, $weeklyRow), 1, $now, '', array()), array('min_days' => 1, 'max_days' => 2, 'min_date' => '2026-12-02', 'max_date' => '2026-12-03'), 'Unused weekly warehouse has no effect');
check($estimate->allocateDates(array($local, $weeklyRow), 2, $now, '', array()), array('min_days' => 7, 'max_days' => 8, 'min_date' => '2026-12-10', 'max_date' => '2026-12-11'), 'Mixed allocation waits for weekly supplier');
$slow = array('qty' => 1, 'delivery_days_min' => 10, 'delivery_days_max' => 12);
check($estimate->allocateDates(array($slow, $weeklyRow), 2, $now, '', array()), array('min_days' => 10, 'max_days' => 12, 'min_date' => '2026-12-15', 'max_date' => '2026-12-17'), 'Slower ordinary warehouse wins');
$bad = $weeklyRow;
$multi = $weeklyRow;
$multi['delivery_batch_day'] = '2,5';
check($estimate->allocateDates(array($multi), 1, $now, '', array()), array('min_days' => 5, 'max_days' => 6, 'min_date' => '2026-12-08', 'max_date' => '2026-12-09'), 'Multiday allocation includes wait until closest batch');
$bad['delivery_batch_cutoff'] = '';
check($estimate->allocateDates(array($bad), 1, $now, '', array()), null, 'Incomplete schedule never promises delivery');
$rows = array(array('qty' => 2, 'delivery_days_min' => 1, 'delivery_days_max' => 2), array('qty' => 10, 'delivery_days_min' => 5, 'delivery_days_max' => 7));
check($estimate->allocate($rows, 1), array(1, 2), 'Priority stock');
check($estimate->allocate($rows, 3), array(5, 7), 'Split stock follows slowest allocation');
check($estimate->allocate($rows, 13), null, 'Insufficient stock');
$rows[0]['delivery_days_min'] = null;
check($estimate->allocate($rows, 1), null, 'Missing higher priority interval cannot be skipped');
$rows[0]['qty'] = 0;
check($estimate->allocate($rows, 1), array(5, 7), 'Zero stock ignored');
$rows[0]['qty'] = -10;
check($estimate->allocate($rows, 1), array(5, 7), 'Negative stock ignored');
echo "PASS: $checks delivery interval, calendar and warehouse allocation checks.\n";
