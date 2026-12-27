<?php
/** Run with: php test/cash_allocation.php (requires pdo_sqlite). */
require_once __DIR__.'/../lib/totalreglements.cash.lib.php';
define('MAIN_DB_PREFIX', 'llx_');

class CashTestDb
{
    public $pdo;

    public function __construct()
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public function escape($value) { return str_replace("'", "''", $value); }
    public function query($sql) { return $this->pdo->query($sql); }
    public function fetch_object($result) { return $result->fetch(PDO::FETCH_OBJ); }
    public function lasterror() { return 'Fixture SQL error'; }
}

function insertRow($db, $table, array $row)
{
    $sql = 'INSERT INTO llx_'.$table.' ('.implode(',', array_keys($row)).') VALUES ('
        .implode(',', array_fill(0, count($row), '?')).')';
    $db->pdo->prepare($sql)->execute(array_values($row));
}

function invoice($db, $id, $type = 0, $entity = 1)
{
    insertRow($db, 'facture', array('rowid' => $id, 'ref' => 'INV-'.$id,
        'type' => $type, 'entity' => $entity, 'fk_soc' => 1));
}

function line($db, $invoice, $type, $amount, $description = '', $discount = null)
{
    insertRow($db, 'facturedet', array('fk_facture' => $invoice, 'product_type' => $type,
        'total_ttc' => $amount, 'description' => $description, 'fk_remise_except' => $discount));
}

function payment($db, $invoice, $amount, $date)
{
    insertRow($db, 'paiement', array('datep' => $date));
    $id = $db->pdo->lastInsertId();
    insertRow($db, 'paiement_facture', array('fk_paiement' => $id,
        'fk_facture' => $invoice, 'amount' => $amount));
}

function origin($db, $deposit, $id, array $amounts, $type = 'propal', $entity = 1)
{
    insertRow($db, $type, array('rowid' => $id, 'ref' => 'SRC-'.$id, 'entity' => $entity, 'fk_soc' => 1));
    $detail = $type === 'propal' ? 'propaldet' : 'commandedet';
    $foreign = $type === 'propal' ? 'fk_propal' : 'fk_commande';
    foreach ($amounts as $productType => $amount) {
        insertRow($db, $detail, array($foreign => $id, 'product_type' => $productType, 'total_ttc' => $amount));
    }
    insertRow($db, 'element_element', array('fk_source' => $id, 'sourcetype' => $type,
        'fk_target' => $deposit, 'targettype' => 'facture'));
}

function expectTotals($db, $start, $end, array $expected, $label)
{
    $profiles = totalreglementsLoadDeposits($db, '1');
    $sql = totalreglementsCashTotalsSql($start, $end, '1', totalreglementsCashLinesSql($profiles));
    $actual = array();
    foreach ($db->query($sql) as $row) {
        if (abs((float) $row['total']) > 0.00001) {
            $actual[(int) $row['product_type']] = round((float) $row['total'], 2);
        }
    }
    ksort($actual);
    ksort($expected);
    if ($actual != $expected) {
        throw new RuntimeException($label.': '.json_encode($actual).' != '.json_encode($expected));
    }
    echo 'OK '.$label.PHP_EOL;
}

$db = new CashTestDb();
foreach (array(
    'facture' => 'rowid INTEGER PRIMARY KEY, ref TEXT, type INTEGER, entity INTEGER, fk_soc INTEGER',
    'facturedet' => 'fk_facture INTEGER, product_type INTEGER, total_ttc REAL, description TEXT, fk_product INTEGER, fk_remise_except INTEGER',
    'paiement' => 'rowid INTEGER PRIMARY KEY, datep TEXT',
    'paiement_facture' => 'fk_paiement INTEGER, fk_facture INTEGER, amount REAL',
    'propal' => 'rowid INTEGER PRIMARY KEY, ref TEXT, entity INTEGER, fk_soc INTEGER',
    'propaldet' => 'fk_propal INTEGER, product_type INTEGER, total_ttc REAL',
    'commande' => 'rowid INTEGER PRIMARY KEY, ref TEXT, entity INTEGER, fk_soc INTEGER',
    'commandedet' => 'fk_commande INTEGER, product_type INTEGER, total_ttc REAL',
    'element_element' => 'fk_source INTEGER, sourcetype TEXT, fk_target INTEGER, targettype TEXT',
    'societe_remise_except' => 'rowid INTEGER PRIMARY KEY, fk_facture_source INTEGER',
) as $table => $columns) {
    $db->pdo->exec('CREATE TABLE llx_'.$table.' ('.$columns.')');
}

// Service deposit: technical product line, duplicate link and zero-value title.
invoice($db, 1, 3);
line($db, 1, 0, 300, '(DEPOSIT) (30%)');
origin($db, 1, 1, array(1 => 1000, 9 => 0));
insertRow($db, 'element_element', array('fk_source' => 1, 'sourcetype' => 'propal', 'fk_target' => 1, 'targettype' => 'facture'));
payment($db, 1, 300, '2026-01-15 12:00:00');
expectTotals($db, '2026-01-01', '2026-02-01', array(1 => 300), 'service deposit, duplicate origin ignored');
$db->pdo->exec('UPDATE llx_facturedet SET fk_product = 123 WHERE fk_facture = 1');
expectTotals($db, '2026-01-01', '2026-02-01', array(1 => 300), 'configured deposit product still inherits origin');
invoice($db, 2);
line($db, 2, 1, 1000);
insertRow($db, 'societe_remise_except', array('rowid' => 1, 'fk_facture_source' => 1));
line($db, 2, 0, -300, '(DEPOSIT)', 1);
payment($db, 2, 700, '2026-05-15 12:00:00');
expectTotals($db, '2026-05-01', '2026-06-01', array(1 => 700), 'final invoice, deduction inherits service type');

// Mixed order, with the deposit and final balance in separate periods.
invoice($db, 3, 3);
line($db, 3, 0, 250, '(DEPOSIT)');
origin($db, 3, 1, array(0 => 400, 1 => 600), 'commande');
payment($db, 3, 250, '2026-02-10');
expectTotals($db, '2026-02-01', '2026-03-01', array(0 => 100, 1 => 150), 'mixed deposit from order');
invoice($db, 4);
line($db, 4, 0, 400);
line($db, 4, 1, 600);
insertRow($db, 'societe_remise_except', array('rowid' => 2, 'fk_facture_source' => 3));
line($db, 4, 0, -250, '(DEPOSIT)', 2);
payment($db, 4, 750, '2026-06-10');
expectTotals($db, '2026-06-01', '2026-06-20', array(0 => 300, 1 => 450), 'mixed final invoice, no double counting');

invoice($db, 5, 3);
line($db, 5, 0, 100, 'Hardware');
line($db, 5, 1, 50, 'Installation');
origin($db, 5, 2, array(1 => 150));
payment($db, 5, 150, '2026-03-10');
expectTotals($db, '2026-03-01', '2026-04-01', array(0 => 100, 1 => 50), 'detailed deposit retains its line categories');

invoice($db, 6, 3);
line($db, 6, 0, 80, '(DEPOSIT)');
payment($db, 6, 80, '2026-04-10');
expectTotals($db, '2026-04-01', '2026-05-01', array(-1 => 80), 'missing origin is unclassified');
invoice($db, 7, 3);
line($db, 7, 0, 75, '(DEPOSIT)');
origin($db, 7, 3, array(1 => 100));
origin($db, 7, 4, array(0 => 100));
payment($db, 7, 75, '2026-08-10');
expectTotals($db, '2026-08-01', '2026-09-01', array(-1 => 75), 'ambiguous origin is unclassified');

invoice($db, 8);
line($db, 8, 0, 125);
line($db, 8, 1, 250);
payment($db, 8, 241, '2026-06-30 12:00:00');
payment($db, 8, 134, '2026-07-01 12:00:00');
expectTotals($db, '2026-06-20', '2026-07-01', array(0 => 80.33, 1 => 160.67), 'partial payment before quarter boundary');
expectTotals($db, '2026-07-01', '2026-08-01', array(0 => 44.67, 1 => 89.33), 'balance in next quarter');
invoice($db, 9);
payment($db, 9, 37, '2026-09-10');
expectTotals($db, '2026-09-01', '2026-10-01', array(-1 => 37), 'invoice without lines retains received amount');

invoice($db, 10, 3);
line($db, 10, 0, 90, '(DEPOSIT)');
origin($db, 10, 5, array(1 => 90), 'propal', 2);
payment($db, 10, 90, '2026-10-10');
invoice($db, 11, 3, 2);
line($db, 11, 0, 500, '(DEPOSIT)');
payment($db, 11, 500, '2026-10-10');
expectTotals($db, '2026-10-01', '2026-11-01', array(-1 => 90), 'entity scope applies to both cash and origins');

expectTotals($db, '2026-11-01', '2026-12-01', array(), 'empty period');
$emptyDb = new CashTestDb();
$emptyDb->pdo->exec('CREATE TABLE llx_facturedet (fk_facture INTEGER, product_type INTEGER, total_ttc REAL)');
$emptyDb->query(totalreglementsCashLinesSql(array()));
echo 'OK no deposits fallback'.PHP_EOL;

payment($db, 1, -50, '2026-12-10');
expectTotals($db, '2026-12-01', '2027-01-01', array(1 => -50), 'negative deposit payment retains service category');
class FailingCashTestDb extends CashTestDb
{
    public function query($sql) { return false; }
}
try {
    totalreglementsLoadDeposits(new FailingCashTestDb(), '1');
    throw new LogicException('SQL failure was ignored');
} catch (RuntimeException $e) {
    echo 'OK SQL failure stops allocation'.PHP_EOL;
}

function expectCashValue($actual, $expected, $label)
{
    if ($actual !== $expected) {
        throw new RuntimeException($label.' : '.json_encode($actual).' != '.json_encode($expected));
    }
    echo 'OK '.$label.PHP_EOL;
}

function periodReport($db, $input)
{
    $values = totalreglementsFormValues($input, 2026, $errors);
    if ($errors) {
        throw new RuntimeException(implode(' ', $errors));
    }
    list($start, $end) = totalreglementsPeriod($values);
    $lines = totalreglementsCashLinesSql(totalreglementsLoadDeposits($db, '1'));
    return totalreglementsReport($db, '1', $lines, totalreglementsRatePeriods($start, $end, $values));
}

foreach (array('regime_fiscal' => '<b>BNC</b>', 'annee' => '2025" autofocus', 'taux_vente' => array('1'),
    'taux_service' => '-1', 'formation_prof' => '101', 'taxe_cci_vente' => '0.0012',
    'taxe_cci_prestation' => '" onfocus="x', 'mois' => '13', 'periodicite' => 'x') as $key => $invalid) {
    $values = totalreglementsFormValues(array($key => $invalid), 2026, $errors);
    expectCashValue(!empty($errors) && $values[$key] !== $invalid, true, 'invalid input rejected: '.$key);
}
foreach (array(array('2026-03-10', '2026-03-09'), array('2026-02-29', '2026-03-01'), array('', '')) as $bad) {
    totalreglementsFormValues(array('periodicite' => 'libre', 'debut' => $bad[0], 'fin' => $bad[1]), 2026, $errors);
    expectCashValue(!empty($errors), true, 'invalid custom range');
}
$free = array('periodicite' => 'libre', 'debut' => '2024-02-29', 'fin' => '2024-02-29');
invoice($db, 12);
line($db, 12, 0, 100);
line($db, 12, 1, 100);
payment($db, 12, 100.01, '2024-02-29 23:59:59');
payment($db, 12, 99.99, '2024-03-01 00:00:00');
$report = periodReport($db, $free);
expectCashValue($report['categories'], array(5001, 5000), 'one day included with deterministic half-cent split');
expectCashValue($report['difference'], 0, 'no artificial discrepancy');
expectCashValue(totalreglementsAllocateCents(array(1 => -50.005, 0 => -50.005)), array(-5001, -5000), 'negative split');
expectCashValue(totalreglementsAllocateCents(array(0 => 10.008, 1 => -1.008)), array(1001, -101), 'opposite signed fractions');
expectCashValue(periodReport($db, array('periodicite'=>'mensuel', 'mois'=>'2', 'annee'=>'2024'))['cash'], 10001, 'leap month');
expectCashValue(periodReport($db, array('annee'=>'2024', 'trimestre'=>'1'))['cash'], 20000, 'first quarter includes both receipts');
$year = array('periodicite' => 'annuel', 'annee' => '2025');
invoice($db, 13);
line($db, 13, 1, 3000);
payment($db, 13, 1000, '2024-06-30 23:59:59');
payment($db, 13, 1000, '2024-07-01 00:00:00');
payment($db, 13, 1000, '2025-12-31 23:59:59');
$annual = periodReport($db, $year);
expectCashValue($annual['cash'], 100000, 'calendar year excludes adjacent years');
expectCashValue($annual['categories'], array(0, 100000), 'annual categories');
expectCashValue($annual['cci'], 44, 'three-decimal CCI');
$bnc = array('regime_fiscal'=>'BNC', 'formation_prof'=>'0');
$transition = periodReport($db, $bnc + array('periodicite'=>'libre', 'debut'=>'2024-06-30', 'fin'=>'2024-07-01'));
expectCashValue($transition['charges'][1], 44200, 'July 2024 BNC change');
$transition = periodReport($db, $bnc + array('periodicite'=>'libre', 'debut'=>'2025-12-31', 'fin'=>'2026-01-15'));
expectCashValue($transition['charges'][1], 32280, '2025 and 2026 BNC rates');
expectCashValue($transition['cci'], 0, 'no BNC CCI');
$manual = periodReport($db, $year + array('taux_service'=>'15,5', 'formation_prof'=>'0', 'taxe_cci_prestation'=>'0'));
expectCashValue(array($manual['charges'][1], $manual['cci']), array(15500, 0), 'manual override and explicit zero');
$empty = periodReport($db, array('periodicite'=>'annuel', 'annee'=>'2027'));
expectCashValue($empty['cash'], 0, 'empty aggregate is a valid zero');
payment($db, 13, 55, '2027-01-01');
$unknown = periodReport($db, array('periodicite'=>'annuel', 'annee'=>'2027'));
expectCashValue(array($unknown['cash'], $unknown['charges']), array(5500, null), 'no extrapolation outside the rate table');
$override = periodReport($db, array('periodicite'=>'annuel', 'annee'=>'2027', 'taux_service'=>'12.30'));
expectCashValue($override['charges'][1], 682, 'manual rate outside table and exact cent calculation');
try {
    totalreglementsPaymentCents(new FailingCashTestDb(), 'SELECT 1');
    throw new LogicException('Failed payment check was accepted');
} catch (RuntimeException $e) {
    echo 'OK failed payment query stops the report'.PHP_EOL;
}
try {
    totalreglementsPaymentCents($db, 'SELECT 0 AS total WHERE 1=0');
    throw new LogicException('Missing control row was accepted');
} catch (RuntimeException $e) {
    echo 'OK missing payment row stops the report'.PHP_EOL;
}
