<?php
/** Cash allocation helpers. These functions never modify Dolibarr documents. */

/** Return the monetary product/service weights of a set of document lines. */
function totalreglementsLineWeights(array $lines)
{
    $amounts = array();
    foreach ($lines as $line) {
        $amount = (float) $line['total_ttc'];
        if (abs($amount) < 0.00000001) {
            continue; // Ignore titles, subtotals and zero-value lines.
        }
        $type = isset($line['product_type']) ? (int) $line['product_type'] : -1;
        if ($type !== 0 && $type !== 1) {
            $type = -1;
        }
        $amounts[$type] = ($amounts[$type] ?? 0) + $amount;
    }
    $total = array_sum($amounts);
    if (abs($total) < 0.00000001) {
        return array(-1 => 1.0);
    }
    $weights = array();
    foreach ($amounts as $type => $amount) {
        if (abs($amount) >= 0.00000001) {
            $weights[$type] = $amount / $total;
        }
    }
    return $weights;
}

/**
 * Dolibarr's global (DEPOSIT) lines have a technical product type of zero.
 * Only those lines inherit their origin's weights. Detailed deposits retain
 * their own line types. An absent or ambiguous origin must not imply a sale.
 */
function totalreglementsDepositWeights(array $lines, array $origins)
{
    $global = false;
    foreach ($lines as $line) {
        if (abs((float) $line['total_ttc']) < 0.00000001) {
            continue;
        }
        if (strpos((string) ($line['description'] ?? ''), '(DEPOSIT)') !== 0
            || !empty($line['fk_remise_except'])) {
            return array('weights' => totalreglementsLineWeights($lines), 'global' => false);
        }
        $global = true;
    }
    $weights = array(-1 => 1.0);
    if ($global && count($origins) === 1) {
        $origin = reset($origins);
        $weights = totalreglementsLineWeights($origin['lines']);
    }
    return array('weights' => $weights, 'global' => $global);
}

/** Load deposit profiles, using actual object links rather than description text. */
function totalreglementsLoadDeposits($db, $entities)
{
    $deposits = array();
    $sql = 'SELECT f.rowid, f.ref, fd.product_type, fd.total_ttc, fd.description,
                fd.fk_product, fd.fk_remise_except
            FROM '.MAIN_DB_PREFIX.'facture f
            LEFT JOIN '.MAIN_DB_PREFIX.'facturedet fd ON fd.fk_facture = f.rowid
            WHERE f.type = 3 AND f.entity IN ('.$entities.')';
    $result = $db->query($sql);
    if (!$result) {
        throw new RuntimeException($db->lasterror());
    }
    while ($row = $db->fetch_object($result)) {
        $id = (int) $row->rowid;
        if (!isset($deposits[$id])) {
            $deposits[$id] = array('ref' => $row->ref, 'lines' => array(), 'origins' => array());
        }
        if ($row->total_ttc !== null) {
            $deposits[$id]['lines'][] = (array) $row;
        }
    }
    if (!$deposits) {
        return array();
    }

    // DISTINCT object links avoid multiplying lines when links are duplicated.
    foreach (array('propal' => array('propaldet', 'fk_propal'),
        'commande' => array('commandedet', 'fk_commande')) as $type => $detail) {
        $sql = 'SELECT f.rowid AS deposit_id, src.rowid AS source_id, src.ref,
                    fd.product_type, fd.total_ttc
                FROM '.MAIN_DB_PREFIX.'facture f
                JOIN (SELECT DISTINCT fk_source, fk_target
                    FROM '.MAIN_DB_PREFIX.'element_element
                    WHERE sourcetype = \''.$type.'\' AND targettype = \'facture\') link
                    ON link.fk_target = f.rowid
                JOIN '.MAIN_DB_PREFIX.$type.' src ON src.rowid = link.fk_source
                    AND src.fk_soc = f.fk_soc
                LEFT JOIN '.MAIN_DB_PREFIX.$detail[0].' fd ON fd.'.$detail[1].' = src.rowid
                WHERE f.type = 3 AND f.entity IN ('.$entities.')
                    AND src.entity IN ('.$entities.')';
        $result = $db->query($sql);
        if (!$result) {
            throw new RuntimeException($db->lasterror());
        }
        while ($row = $db->fetch_object($result)) {
            $id = (int) $row->deposit_id;
            $key = $type.':'.$row->source_id;
            if (!isset($deposits[$id]['origins'][$key])) {
                $deposits[$id]['origins'][$key] = array('ref' => $row->ref, 'lines' => array());
            }
            if ($row->total_ttc !== null) {
                $deposits[$id]['origins'][$key]['lines'][] = (array) $row;
            }
        }
    }
    foreach ($deposits as &$deposit) {
        $profile = totalreglementsDepositWeights($deposit['lines'], $deposit['origins']);
        $deposit['weights'] = $profile['weights'];
        $deposit['global'] = $profile['global'];
        unset($deposit['lines']);
    }
    unset($deposit);
    return $deposits;
}

/**
 * Virtual invoice lines with corrected deposit categories. Signed amounts and
 * invoice totals are conserved, including negative deductions of paid deposits.
 * Only paiement_facture is subsequently counted as a new cash receipt.
 */
function totalreglementsCashLinesSql(array $deposits)
{
    if (!$deposits) {
        return 'SELECT fk_facture, product_type, total_ttc FROM '.MAIN_DB_PREFIX.'facturedet';
    }
    $rows = array();
    foreach ($deposits as $id => $deposit) {
        foreach ($deposit['weights'] as $type => $weight) {
            $rows[] = 'SELECT '.((int) $id).' AS fk_facture, '.((int) $type).' AS product_type,
                CAST('.sprintf('%.16F', $weight).' AS DECIMAL(24,16)) AS weight';
        }
    }
    $profiles = implode(' UNION ALL ', $rows);
    return 'SELECT fd.fk_facture,
                CASE WHEN own.fk_facture IS NOT NULL THEN own.product_type
                    WHEN prior.fk_facture IS NOT NULL THEN prior.product_type
                    ELSE fd.product_type END AS product_type,
                fd.total_ttc * COALESCE(own.weight, prior.weight, 1) AS total_ttc
            FROM '.MAIN_DB_PREFIX.'facturedet fd
            LEFT JOIN ('.$profiles.') own ON own.fk_facture = fd.fk_facture
            LEFT JOIN '.MAIN_DB_PREFIX.'societe_remise_except re ON re.rowid = fd.fk_remise_except
            LEFT JOIN ('.$profiles.') prior ON prior.fk_facture = re.fk_facture_source
                AND own.fk_facture IS NULL';
}

/** Build the period's cash totals. Dates must already be escaped by DoliDB. */
function totalreglementsCashTotalsSql($start, $endExclusive, $entities, $cashLinesSql)
{
    $payments = 'FROM '.MAIN_DB_PREFIX.'paiement p
        JOIN '.MAIN_DB_PREFIX.'paiement_facture pf ON p.rowid = pf.fk_paiement
        JOIN '.MAIN_DB_PREFIX.'facture f ON pf.fk_facture = f.rowid';
    $lineTotals = 'SELECT fk_facture, SUM(total_ttc) AS total_ttc
        FROM '.MAIN_DB_PREFIX.'facturedet GROUP BY fk_facture';
    $period = "p.datep >= '".$start."' AND p.datep < '".$endExclusive."'
        AND f.entity IN (".$entities.")";

    return 'SELECT typed_totals.product_type, SUM(typed_totals.total) AS total FROM (
        SELECT COALESCE(fd.product_type, 1) AS product_type,
            SUM(pf.amount * fd.total_ttc / fl.total_ttc) AS total
        '.$payments.'
        JOIN ('.$lineTotals.') fl ON fl.fk_facture = f.rowid
        JOIN ('.$cashLinesSql.') fd ON f.rowid = fd.fk_facture
        WHERE '.$period.' AND fl.total_ttc <> 0
        GROUP BY COALESCE(fd.product_type, 1)
        UNION ALL
        SELECT -1 AS product_type, SUM(pf.amount) AS total
        '.$payments.'
        LEFT JOIN ('.$lineTotals.') fl ON fl.fk_facture = f.rowid
        WHERE '.$period.' AND (fl.total_ttc IS NULL OR fl.total_ttc = 0)
        ) typed_totals WHERE typed_totals.total IS NOT NULL
        GROUP BY typed_totals.product_type';
}

/** Normaliser les paramètres avant tout affichage ou calcul. */
function totalreglementsFormValues(array $post, $currentYear, &$errors)
{
    $errors = array();
    $values = array();
    $options = array('periodicite' => array('trimestriel', 'mensuel', 'annuel', 'libre'),
        'regime_fiscal' => array('BIC', 'BNC'));
    foreach ($options as $name => $choices) {
        $value = $post[$name] ?? $choices[0];
        if (!in_array($value, $choices, true)) {
            $errors[] = 'Périodicité ou régime fiscal invalide.';
            $value = $choices[0];
        }
        $values[$name] = $value;
    }
    foreach (array('annee' => array(2000, 2100, $currentYear), 'mois' => array(1, 12, 1), 'trimestre' => array(1, 4, 1)) as $name => $range) {
        $raw = $post[$name] ?? (string) $range[2];
        if (!is_string($raw) || !preg_match('/^[0-9]{1,4}$/D', $raw) || (int) $raw < $range[0] || (int) $raw > $range[1]) {
            $errors[] = 'Année, mois ou trimestre invalide.';
            $raw = $range[2];
        }
        $values[$name] = (int) $raw;
    }
    foreach (array('debut' => '-01-01', 'fin' => '-12-31') as $name => $suffix) {
        $fallback = $values['annee'].$suffix;
        $date = $post[$name] ?? ($values['periodicite'] === 'libre' ? '' : $fallback);
        if (!is_string($date) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts)
            || $parts[1] < 2000 || $parts[1] > 2100 || !checkdate($parts[2], $parts[3], $parts[1])) {
            $errors[] = 'Choisissez deux dates valides entre 2000 et 2100.';
            $date = $fallback;
        }
        $values[$name] = $date;
    }
    if ($values['periodicite'] === 'libre' && $values['debut'] > $values['fin']) {
        $errors[] = 'La date de début doit précéder ou égaler la date de fin.';
    }
    foreach (array('taux_vente', 'taux_service', 'formation_prof', 'taxe_cci_vente', 'taxe_cci_prestation') as $name) {
        $raw = $post[$name] ?? '';
        $value = is_string($raw) ? str_replace(',', '.', trim($raw)) : null;
        if ($value !== '' && ($value === null || !preg_match('/^[0-9]{1,3}(?:\.[0-9]{1,3})?$/D', $value) || (float) $value > 100)) {
            $errors[] = 'Les taux doivent être compris entre 0 et 100 %, avec trois décimales au maximum.';
            $value = '';
        }
        $values[$name] = $value;
    }
    return $values;
}

/** Intervalle civil semi-ouvert, y compris pour une journée isolée. */
function totalreglementsPeriod(array $form)
{
    $mode = $form['periodicite'];
    if ($mode === 'libre') {
        return array($form['debut'], (new DateTimeImmutable($form['fin']))->modify('+1 day')->format('Y-m-d'));
    }
    $months = array('annuel' => 12, 'trimestriel' => 3, 'mensuel' => 1);
    $month = $mode === 'annuel' ? 1 : ($mode === 'mensuel' ? $form['mois'] : 3 * $form['trimestre'] - 2);
    $start = new DateTimeImmutable(sprintf('%04d-%02d-01', $form['annee'], $month));
    return array($start->format('Y-m-d'), $start->modify('+'.$months[$mode].' months')->format('Y-m-d'));
}

/** Taux standards de métropole hors Acre et Cipav. CSS art. D613-4, décrets 2024-484 et 2025-943. */
function totalreglementsRateSchedule()
{
    // La fin du barème connu est explicite pour ne pas extrapoler aux années suivantes.
    return array('2023-01-01' => 21.10, '2024-07-01' => 23.10, '2025-01-01' => 24.60,
        '2026-01-01' => 25.60, '2027-01-01' => null);
}

/** Découper uniquement aux changements de taux effectifs. Un champ vide suit le barème. */
function totalreglementsRatePeriods($start, $end, array $form)
{
    if ($start >= $end) {
        return array();
    }
    $bnc = $form['regime_fiscal'] === 'BNC';
    $periods = array();
    $bncRate = null;
    $schedule = totalreglementsRateSchedule();
    $schedule[$end] = null;
    ksort($schedule);
    foreach ($schedule as $boundary => $nextRate) {
        if ($start < $boundary) {
            $rates = array('taux_vente' => $bncRate === null ? null : 12.30,
                'taux_service' => ($bnc || $bncRate === null) ? $bncRate : 21.20,
                'formation_prof' => $bnc ? 0.20 : 0.10,
                'taxe_cci_vente' => $bnc ? 0.0 : 0.015,
                'taxe_cci_prestation' => $bnc ? 0.0 : 0.044);
            foreach ($rates as $key => $default) {
                if ($form[$key] !== '' && !($bnc && strpos($key, 'taxe_cci_') === 0)) {
                    $rates[$key] = (float) $form[$key];
                }
            }
            $last = count($periods) - 1;
            if ($last >= 0 && $periods[$last]['rates'] === $rates) {
                $periods[$last]['end'] = $boundary;
            } else {
                $periods[] = array('start' => $start, 'end' => $boundary, 'rates' => $rates);
            }
            $start = $boundary;
        }
        if ($boundary === $end) {
            break;
        }
        $bncRate = $nextRate;
    }
    return $periods;
}

/**
 * Arrondir la somme des catégories indépendamment de la requête de contrôle.
 * Répartir les centimes manquants par reste décroissant, puis par type stable.
 * Les remboursements suivent la même règle en sens inverse.
 */
function totalreglementsAllocateCents(array $totals, $target = null)
{
    ksort($totals, SORT_NUMERIC);
    $cents = $remainders = array();
    foreach ($totals as $type => $total) {
        $exact = round($total * 100, 6);
        $cents[$type] = (int) round($exact);
        $remainders[$type] = round($exact - $cents[$type], 6);
    }
    $difference = ($target ?? (int) round(array_sum($totals) * 100)) - array_sum($cents);
    if (!$difference) {
        return $cents;
    }
    $direction = $difference <=> 0;
    $keys = array_keys($totals);
    usort($keys, function ($a, $b) use ($remainders, $direction) {
        $order = $direction * ($remainders[$b] <=> $remainders[$a]);
        // À reste égal, conserver l’arrondi du négoce avant celui des services.
        return $order ?: ($b <=> $a);
    });
    for ($i = 0; $i < abs($difference); $i++) {
        $cents[$keys[$i]] += $direction;
    }
    return $cents;
}

/** Un agrégat vide vaut zéro. Une requête ou une lecture en échec ne vaut jamais zéro. */
function totalreglementsPaymentCents($db, $sql)
{
    $result = $db->query($sql);
    $row = $result ? $db->fetch_object($result) : false;
    if (!$row || !isset($row->total) || !is_numeric($row->total)) {
        throw new RuntimeException('Impossible de vérifier le total des règlements Dolibarr. Calcul interrompu.');
    }
    return (int) round((float) $row->total * 100);
}

/** Un règlement reste dans sa période de taux. Les arrondis du CA portent sur le bilan complet. */
function totalreglementsReport($db, $entities, $lines, array $periods)
{
    $totals = array(0 => 0.0, 1 => 0.0);
    $parts = array();
    $charges = array(0 => 0, 1 => 0);
    $cci = 0;
    $available = true;
    foreach ($periods as $i => $period) {
        $start = $db->escape($period['start']);
        $end = $db->escape($period['end']);
        $sql = totalreglementsCashTotalsSql($start, $end, $entities, $lines);
        $result = $db->query($sql);
        if (!$result) {
            throw new RuntimeException('Ventilation indisponible.');
        }
        while ($row = $db->fetch_object($result)) {
            $type = (int) $row->product_type;
            if ($type !== -1 && $type !== 0) {
                $type = 1; // Regrouper les lignes déjà traitées comme services par le module.
            }
            $totals[$type] = ($totals[$type] ?? 0) + (float) $row->total;
            $parts[$type][$i] = ($parts[$type][$i] ?? 0) + (float) $row->total;
        }
    }
    $start = $db->escape($periods[0]['start']);
    $end = $db->escape($periods[count($periods) - 1]['end']);
    $sql = "SELECT COALESCE(SUM(pf.amount), 0) AS total
            FROM ".MAIN_DB_PREFIX."paiement p
            JOIN ".MAIN_DB_PREFIX."paiement_facture pf ON p.rowid = pf.fk_paiement
            JOIN ".MAIN_DB_PREFIX."facture f ON pf.fk_facture = f.rowid
            WHERE p.datep >= '".$start."' AND p.datep < '".$end."'
            AND f.entity IN (".$entities.")";
    $paymentCents = totalreglementsPaymentCents($db, $sql);
    $cents = totalreglementsAllocateCents($totals);
    foreach ($parts as $type => $amounts) {
        if ($type === -1) {
            continue;
        }
        $base = $fees = 0;
        foreach (totalreglementsAllocateCents($amounts, $cents[$type]) as $i => $amount) {
            $rates = $periods[$i]['rates'];
            $rate = $rates[$type === 0 ? 'taux_vente' : 'taux_service'];
            if ($rate === null && $amount !== 0) {
                $available = false;
                continue;
            }
            // Centimes × millièmes de pourcentage. Tronquer une seule fois par catégorie.
            $base += $amount * (int) round(($rate + $rates['formation_prof']) * 1000);
            $fees += $amount * (int) round($rates[$type === 0 ? 'taxe_cci_vente' : 'taxe_cci_prestation'] * 1000);
        }
        $charges[$type] = intdiv($base, 100000);
        $cci += intdiv($fees, 100000);
    }
    return array('cash' => $paymentCents, 'categories' => $cents, 'charges' => $available ? $charges : null,
        'cci' => $available ? $cci : null, 'difference' => $paymentCents - array_sum($cents));
}
