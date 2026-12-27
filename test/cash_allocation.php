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

function line($db, $invoice, $type, $amount, $description = '', $discount = null, $ht = null)
{
    insertRow($db, 'facturedet', array('fk_facture' => $invoice, 'product_type' => $type,
        'total_ttc' => $amount, 'total_ht' => $ht ?? $amount, 'description' => $description, 'fk_remise_except' => $discount));
}

function payment($db, $invoice, $amount, $date)
{
    if (strlen($date) === 10) {
        $date .= ' 00:00:00';
    }
    $entity = $db->pdo->query('SELECT entity FROM llx_facture WHERE rowid = '.(int) $invoice)->fetchColumn();
    insertRow($db, 'paiement', array('datep' => $date, 'amount' => $amount, 'entity' => $entity));
    $id = $db->pdo->lastInsertId();
    insertRow($db, 'paiement_facture', array('fk_paiement' => $id,
        'fk_facture' => $invoice, 'amount' => $amount));
    return (int) $id;
}

function origin($db, $deposit, $id, array $amounts, $type = 'propal', $entity = 1)
{
    insertRow($db, $type, array('rowid' => $id, 'ref' => 'SRC-'.$id, 'entity' => $entity, 'fk_soc' => 1));
    $detail = $type === 'propal' ? 'propaldet' : 'commandedet';
    $foreign = $type === 'propal' ? 'fk_propal' : 'fk_commande';
    foreach ($amounts as $productType => $amount) {
        insertRow($db, $detail, array($foreign => $id, 'product_type' => $productType, 'total_ttc' => $amount, 'total_ht' => $amount));
    }
    insertRow($db, 'element_element', array('fk_source' => $id, 'sourcetype' => $type,
        'fk_target' => $deposit, 'targettype' => 'facture'));
}

function expectTotals($db, $start, $end, array $expected, $label)
{
    $profiles = totalreglementsLoadDeposits($db, '1');
    $form = totalreglementsFormValues(array(), 2026, $errors);
    $report = totalreglementsReport($db, '1', $profiles, totalreglementsRatePeriods($start, $end, $form));
    $actual = array_map(function ($cents) { return $cents / 100; }, array_filter($report['categories']));
    ksort($actual);
    ksort($expected);
    if ($actual != $expected) {
        throw new RuntimeException($label.': '.json_encode($actual).' != '.json_encode($expected));
    }
    echo 'OK '.$label.PHP_EOL;
}

$db = new CashTestDb();
foreach (array(
    'facture' => 'rowid INTEGER PRIMARY KEY, ref TEXT, type INTEGER, entity INTEGER, fk_soc INTEGER, total_ttc REAL',
    'facturedet' => 'fk_facture INTEGER, product_type INTEGER, total_ttc REAL, total_ht REAL, description TEXT, fk_product INTEGER, fk_remise_except INTEGER',
    'paiement' => 'rowid INTEGER PRIMARY KEY, datep DATETIME, ref TEXT, amount REAL, entity INTEGER DEFAULT 1',
    'paiement_facture' => 'fk_paiement INTEGER, fk_facture INTEGER, amount REAL',
    'propal' => 'rowid INTEGER PRIMARY KEY, ref TEXT, entity INTEGER, fk_soc INTEGER',
    'propaldet' => 'fk_propal INTEGER, product_type INTEGER, total_ttc REAL, total_ht REAL',
    'commande' => 'rowid INTEGER PRIMARY KEY, ref TEXT, entity INTEGER, fk_soc INTEGER',
    'commandedet' => 'fk_commande INTEGER, product_type INTEGER, total_ttc REAL, total_ht REAL',
    'element_element' => 'fk_source INTEGER, sourcetype TEXT, fk_target INTEGER, targettype TEXT',
    'societe_remise_except' => 'rowid INTEGER PRIMARY KEY, fk_facture_source INTEGER, fk_facture INTEGER, fk_facture_line INTEGER, entity INTEGER DEFAULT 1, fk_soc INTEGER DEFAULT 1, amount_ttc REAL, amount_ht REAL',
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
$emptyDb->pdo->exec('CREATE TABLE llx_facture (rowid INTEGER, ref TEXT, type INTEGER, entity INTEGER)');
$emptyDb->pdo->exec('CREATE TABLE llx_facturedet (fk_facture INTEGER, product_type INTEGER, total_ttc REAL, total_ht REAL, description TEXT, fk_product INTEGER, fk_remise_except INTEGER)');
if (totalreglementsLoadDeposits($emptyDb, '1')) {
    throw new LogicException('Unexpected deposit');
}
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
    $lines = totalreglementsLoadDeposits($db, '1');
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
    totalreglementsReport(new FailingCashTestDb(), '1', array(), array(array('start'=>'2026-01-01', 'end'=>'2027-01-01')));
    throw new LogicException('Failed payment check was accepted');
} catch (RuntimeException $e) {
    echo 'OK failed payment query stops the report'.PHP_EOL;
}

// All amounts and dates below are synthetic.
function dayReport($db, $date, $options = array())
{
    return periodReport($db, $options + array('periodicite' => 'libre', 'debut' => $date, 'fin' => $date));
}

invoice($db, 14);
line($db, 14, 0, 100);
$split = payment($db, 14, 80, '2026-03-01');
$db->pdo->exec('UPDATE llx_paiement SET amount = 100 WHERE rowid = '.$split);
$r = dayReport($db, '2026-03-01');
expectCashValue(array($r['cash'], $r['difference'], $r['charges']), array(10000, 2000, null), 'independent payment header');
insertRow($db, 'paiement_facture', array('fk_paiement'=>$split, 'fk_facture'=>13, 'amount'=>20));
$r = dayReport($db, '2026-03-01');
expectCashValue(array($r['cash'], $r['categories'], $r['issues']), array(10000, array(8000, 2000), array()), 'split counted once');
insertRow($db, 'paiement', array('amount'=>32, 'datep'=>'2026-03-02 00:00:00'));
insertRow($db, 'paiement', array('amount'=>99, 'entity'=>2, 'datep'=>'2026-03-02 00:00:00'));
$r = dayReport($db, '2026-03-02');
expectCashValue(array($r['cash'], $r['difference'], count($r['issues'])), array(3200, 3200, 1), 'orphan receipt in current entity');
$a = payment($db, 14, 40, '2026-03-03');
$b = payment($db, 14, 60, '2026-03-03');
$db->pdo->exec('UPDATE llx_paiement SET amount = 50 WHERE rowid IN ('.$a.','.$b.')');
$r = dayReport($db, '2026-03-03');
expectCashValue(array($r['difference'], count($r['issues']), $r['charges']), array(0, 2, null), 'opposite discrepancies stay visible');

invoice($db, 15);
line($db, 15, 0, 400);
line($db, 15, 1, 600);
insertRow($db, 'societe_remise_except', array('rowid'=>3, 'fk_facture_source'=>1, 'fk_facture'=>15, 'amount_ht'=>300, 'amount_ttc'=>300));
payment($db, 15, 700, '2026-03-04');
$r = dayReport($db, '2026-03-04');
expectCashValue(array($r['categories'], $r['deposits'][15][1]), array(array(40000, 30000), 'INV-15'), 'service deposit applied to mixed balance');
line($db, 15, 0, -300, '(DEPOSIT)', 3);
expectCashValue(dayReport($db, '2026-03-04')['categories'], array(40000, 30000), 'same credit only deducted once');

invoice($db, 16, 2);
line($db, 16, 1, -200);
invoice($db, 17);
line($db, 17, 0, 400);
line($db, 17, 1, 600);
insertRow($db, 'societe_remise_except', array('rowid'=>4, 'fk_facture_source'=>16, 'fk_facture'=>17, 'amount_ht'=>200, 'amount_ttc'=>200));
payment($db, 17, 800, '2026-03-05');
expectCashValue(dayReport($db, '2026-03-05')['categories'], array(40000, 40000), 'credit note applied to services');
$db->pdo->exec('UPDATE llx_societe_remise_except SET fk_facture = NULL, fk_facture_line = 123 WHERE rowid = 4');
line($db, 17, 0, -200, '(CREDIT_NOTE)', 4);
expectCashValue(dayReport($db, '2026-03-05')['categories'], array(40000, 40000), 'credit note deducted as invoice line');
payment($db, 16, -100, '2026-03-06');
expectCashValue(dayReport($db, '2026-03-06')['categories'], array(0, -10000), 'actual refund remains negative');

invoice($db, 18);
line($db, 18, 1, 500);
line($db, 18, 0, -50, 'Discount');
payment($db, 18, 450, '2026-03-07');
expectCashValue(dayReport($db, '2026-03-07')['categories'], array(0, 45000), 'technical discount on services');
invoice($db, 19);
line($db, 19, null, 50);
payment($db, 19, 50, '2026-03-08');
invoice($db, 20);
line($db, 20, 9, 50);
payment($db, 20, -50, '2026-03-08');
$r = dayReport($db, '2026-03-08');
expectCashValue(array($r['categories'][-1], count($r['issues']), $r['charges']), array(0, 2, null), 'unknown types cannot cancel warnings');

invoice($db, 21);
line($db, 21, 0, 120, '', null, 100);
line($db, 21, 1, 110, '', null, 100);
payment($db, 21, 115, '2026-03-09');
$r = dayReport($db, '2026-03-09');
expectCashValue(array($r['cash'], $r['categories'], $r['difference']), array(11500, array(5000, 5000), 0), 'partial receipt with mixed VAT');
invoice($db, 22);
line($db, 22, 1, 0.1);
line($db, 22, 1, 0.2);
line($db, 22, 1, -0.3);
payment($db, 22, 10, '2026-03-11');
expectCashValue(dayReport($db, '2026-03-11')['categories'][-1], 1000, 'near zero denominator');
expectCashValue(dayReport($db, '2024-03-01')['categories'], array(4999, 5000), 'second payment corrects first half cent');
expectCashValue(dayReport($db, '2026-03-07', array('cci'=>'exonere', 'taxe_cci_prestation'=>'5'))['cci'], 0, 'exemption prevents stale CCI override');
expectCashValue(dayReport($db, '2026-03-07', array('regime_fiscal'=>'ARTISAN'))['charges'][1], 9675, 'artisan training rate');
expectCashValue(dayReport($db, '2026-03-07', array('regime_fiscal'=>'CIPAV'))['charges'][1], 10530, 'Cipav rate with training');
expectCashValue(dayReport($db, '2024-06-30', array('regime_fiscal'=>'CIPAV'))['charges'][1], 21400, 'Cipav before July 2024');
expectCashValue(dayReport($db, '2024-07-01', array('regime_fiscal'=>'CIPAV'))['charges'][1], 23400, 'Cipav from July 2024');
expectCashValue(dayReport($db, '2026-03-09', array('taux_service'=>'2.455', 'formation_prof'=>'0'))['charges'][1], 123, 'charges rounded to nearest cent');

invoice($db, 23, 3);
line($db, 23, 0, 115, '(DEPOSIT)', null, 100);
origin($db, 23, 6, array(0=>100, 1=>100));
$db->pdo->exec('UPDATE llx_propaldet SET total_ttc = 120 WHERE fk_propal = 6 AND product_type = 0');
$db->pdo->exec('UPDATE llx_propaldet SET total_ttc = 110 WHERE fk_propal = 6 AND product_type = 1');
payment($db, 23, 115, '2026-03-12');
expectCashValue(dayReport($db, '2026-03-12')['categories'], array(5000, 5000), 'deposit uses untaxed origin weights');
invoice($db, 24);
line($db, 24, 0, 120, '', null, 100);
line($db, 24, 1, 110, '', null, 100);
insertRow($db, 'societe_remise_except', array('rowid'=>5, 'fk_facture_source'=>23, 'fk_facture'=>24, 'amount_ht'=>100, 'amount_ttc'=>115));
payment($db, 24, 115, '2026-03-13');
expectCashValue(dayReport($db, '2026-03-13')['categories'], array(5000, 5000), 'mixed VAT balance matches deposit');
$db->pdo->exec('UPDATE llx_facture SET total_ttc = 230 WHERE rowid = 24');
expectCashValue(dayReport($db, '2026-03-13')['issues'], array(), 'applied credits leave invoice face value unchanged');
$db->pdo->exec('UPDATE llx_facture SET total_ttc = 231 WHERE rowid = 24');
expectCashValue(dayReport($db, '2026-03-13')['charges'], null, 'header mismatch blocks estimate');
invoice($db, 25);
line($db, 25, 0, 60);
line($db, 25, 1, 40);
line($db, 25, 0, -10, 'Discount', 6);
payment($db, 25, 90, '2026-03-14');
expectCashValue(dayReport($db, '2026-03-14')['charges'], null, 'unresolved mixed discount blocks estimate');
