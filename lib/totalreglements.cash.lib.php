<?php
/** Cash allocation helpers. These functions never modify Dolibarr documents. */

/** Return the monetary product/service weights of a set of document lines. */
function totalreglementsLineWeights(array $lines)
{
    $amounts = array();
    foreach ($lines as $line) {
        $amount = (float) $line['total_ht'];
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
    if (abs($total) < 0.005) {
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
    $sql = 'SELECT f.rowid, f.ref, fd.product_type, fd.total_ttc, fd.total_ht, fd.description,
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
                    fd.product_type, fd.total_ttc, fd.total_ht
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

/** Read all rows or stop the report. An unavailable check must never look successful. */
function totalreglementsRows($db, $sql)
{
    $result = $db->query($sql);
    if (!$result) {
        throw new RuntimeException($db->lasterror());
    }
    while ($row = $db->fetch_object($result)) {
        yield $row;
    }
}

/** Collect the payment once, keeping individual allocations for reconciliation. */
function totalreglementsReceipts($db, $entities, $start, $end)
{
    $sql = "SELECT p.rowid, p.ref, p.datep, p.amount, f.rowid AS invoice_id,
                f.ref AS invoice_ref, pf.amount AS allocated
        FROM ".MAIN_DB_PREFIX."paiement p
        LEFT JOIN ".MAIN_DB_PREFIX."paiement_facture pf ON pf.fk_paiement = p.rowid
        LEFT JOIN ".MAIN_DB_PREFIX."facture f ON f.rowid = pf.fk_facture AND f.entity IN (".$entities.")
        WHERE p.entity IN (".$entities.") AND p.datep >= '".$start."' AND p.datep < '".$end."'
        ORDER BY p.datep, p.rowid, f.rowid";
    $payments = array();
    foreach (totalreglementsRows($db, $sql) as $row) {
        $id = (int) $row->rowid;
        if (!isset($payments[$id])) {
            $payments[$id] = array('ref' => $row->ref ?: '#'.$id, 'date' => $row->datep,
                'amount' => (int) round($row->amount * 100), 'invoices' => array(), 'refs' => array(), 'missing' => false);
        }
        if ($row->invoice_id === null || $row->allocated === null || $row->amount === null) {
            $payments[$id]['missing'] = true;
            continue;
        }
        $invoice = (int) $row->invoice_id;
        $payments[$id]['refs'][$invoice] = $row->invoice_ref;
        $payments[$id]['invoices'][$invoice] = ($payments[$id]['invoices'][$invoice] ?? 0) + $row->allocated;
    }
    return $payments;
}

/** One net invoice profile for both Dolibarr credit mechanisms. Never add a credit to cash. */
function totalreglementsInvoiceProfiles($db, $entities, $ids, $start, $deposits)
{
    $profiles = array();
    foreach (array_chunk($ids, 400) as $chunk) {
        $list = implode(',', array_map('intval', $chunk));
        $sql = "SELECT f.rowid AS id, f.ref, f.total_ttc AS invoice_total, fd.product_type,
                fd.total_ttc, fd.total_ht, fd.fk_remise_except AS discount_id,
                r.fk_facture_source AS source_id, 0 AS applied
            FROM ".MAIN_DB_PREFIX."facture f
            LEFT JOIN ".MAIN_DB_PREFIX."facturedet fd ON fd.fk_facture = f.rowid
            LEFT JOIN ".MAIN_DB_PREFIX."societe_remise_except r ON r.rowid = fd.fk_remise_except
                AND r.entity IN (".$entities.") AND r.fk_soc = f.fk_soc
            WHERE f.rowid IN (".$list.") AND f.entity IN (".$entities.")
            UNION ALL
            SELECT f.rowid, f.ref, f.total_ttc, NULL, -r.amount_ttc, -r.amount_ht,
                r.rowid, r.fk_facture_source, 1
            FROM ".MAIN_DB_PREFIX."facture f
            JOIN ".MAIN_DB_PREFIX."societe_remise_except r ON r.fk_facture = f.rowid
                AND r.fk_soc = f.fk_soc AND r.entity IN (".$entities.")
            WHERE f.rowid IN (".$list.") AND f.entity IN (".$entities.")
                AND r.fk_facture_line IS NULL
                AND NOT EXISTS (SELECT 1 FROM ".MAIN_DB_PREFIX."facturedet d
                    WHERE d.fk_facture = f.rowid AND d.fk_remise_except = r.rowid)";
        $lines = $sources = $previous = array();
        foreach (totalreglementsRows($db, $sql) as $row) {
            $lines[$row->id][] = $row;
            if ($row->source_id && !isset($deposits[$row->source_id])) {
                $sources[(int) $row->source_id] = array();
            }
        }
        // Credit notes carry their own categories, even when a discount line is typed as a product.
        foreach (array_chunk(array_keys($sources), 400) as $sourceIds) {
            $sql = "SELECT f.rowid, d.product_type, d.total_ht
                FROM ".MAIN_DB_PREFIX."facture f JOIN ".MAIN_DB_PREFIX."facturedet d ON d.fk_facture = f.rowid
                WHERE f.rowid IN (".implode(',', $sourceIds).") AND f.entity IN (".$entities.") AND f.type = 2";
            foreach (totalreglementsRows($db, $sql) as $row) {
                $sources[$row->rowid][] = (array) $row;
            }
        }
        $sql = "SELECT pf.fk_facture, SUM(pf.amount) AS paid
            FROM ".MAIN_DB_PREFIX."paiement_facture pf JOIN ".MAIN_DB_PREFIX."paiement p ON p.rowid = pf.fk_paiement
            WHERE pf.fk_facture IN (".$list.") AND p.entity IN (".$entities.") AND p.datep < '".$start."'
            GROUP BY pf.fk_facture";
        foreach (totalreglementsRows($db, $sql) as $row) {
            $previous[$row->fk_facture] = (float) $row->paid;
        }
        foreach ($lines as $id => $rows) {
            $profiles[$id] = totalreglementsInvoiceProfile($id, $rows, $sources, $deposits);
            $profiles[$id]['paid'] = $previous[$id] ?? 0;
        }
    }
    return $profiles;
}

function totalreglementsInvoiceProfile($id, $rows, $sources, $deposits)
{
    $net = $gross = 0.0;
    $amounts = $types = $used = $warnings = array();
    if (isset($deposits[$id])) {
        $used[$id] = true;
    }
    foreach ($rows as $line) {
        if ($line->total_ttc > 0 && !$line->discount_id) {
            $types[$line->product_type === null ? -1 : (int) $line->product_type] = true;
        }
    }
    foreach ($rows as $line) {
        $ttc = (float) $line->total_ttc;
        $net += $ttc;
        if (!$line->applied) {
            $gross += $ttc;
        }
        if (!$ttc && !(float) $line->total_ht) {
            continue;
        }
        $source = (int) $line->source_id;
        $type = $line->product_type === null ? -1 : (int) $line->product_type;
        if (isset($deposits[$id]) && $deposits[$id]['global']) {
            $weights = $deposits[$id]['weights'];
        } elseif (isset($deposits[$source])) {
            $weights = $deposits[$source]['weights'];
            $used[$source] = true;
        } elseif ($source) {
            $weights = totalreglementsLineWeights($sources[$source] ?? array());
        } else {
            // A technical reduction on a single activity belongs to that activity.
            if ($ttc < 0 && count($types) === 1 && ($line->discount_id || $type === 0 || $type === 1)) {
                $type = key($types);
            } elseif ($line->discount_id) {
                $type = -1;
            }
            $weights = array(($type === 0 || $type === 1) ? $type : -1 => 1.0);
        }
        if (isset($weights[-1]) || $line->total_ht === null || ($ttc && !(float) $line->total_ht)) {
            $warnings['Activité ou montant HT non identifié'] = true;
        }
        foreach ($weights as $key => $weight) {
            $amounts[$key] = ($amounts[$key] ?? 0) + $weight * (float) $line->total_ht;
        }
    }
    if (abs($net) < 0.005) {
        $warnings['Solde nul ou sans lignes'] = true;
    }
    foreach ($amounts as $amount) {
        if ($amount * ($net <=> 0) < -0.005) {
            $warnings['Réduction supérieure au montant de son activité'] = true;
        }
    }
    if ($warnings) {
        $amounts = array(-1 => $net);
    }
    $expected = $rows[0]->invoice_total;
    if ($expected !== null && abs($expected - $gross) > 0.005) {
        $warnings['Facture TTC '.number_format($expected, 2, ',', ' ').' €, lignes TTC '.number_format($gross, 2, ',', ' ').' €'] = true;
    }
    return array('ref' => $rows[0]->ref, 'net' => $net, 'amounts' => $amounts,
        'warnings' => array_keys($warnings), 'deposits' => array_keys($used));
}

/** Round cumulative allocations. Differences between successive balances are additive across periods. */
function totalreglementsPaidCents($profile, $paid)
{
    if (abs($profile['net']) < 0.005) {
        return array(-1 => (int) round($paid * 100));
    }
    $parts = array();
    foreach ($profile['amounts'] as $type => $ht) {
        $parts[$type] = $paid * $ht / $profile['net'];
    }
    return totalreglementsAllocateCents($parts);
}

/** Normaliser les paramètres avant tout affichage ou calcul. */
function totalreglementsFormValues(array $post, $currentYear, &$errors)
{
    $errors = array();
    $values = array();
    $options = array('periodicite' => array('trimestriel', 'mensuel', 'annuel', 'libre'),
        'regime_fiscal' => array('BIC', 'BNC', 'CIPAV', 'ARTISAN'),
        'cci' => array('standard', 'exonere'));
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

/** Taux standards de métropole hors Acre. CSS art. D613-4, décrets 2024-484 et 2025-943. */
function totalreglementsRateSchedule($cipav = false)
{
    if ($cipav) {
        return array('2023-01-01' => 21.20, '2024-07-01' => 23.20, '2027-01-01' => null);
    }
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
    $bnc = in_array($form['regime_fiscal'], array('BNC', 'CIPAV'), true);
    $cci = $form['regime_fiscal'] === 'BIC' && $form['cci'] === 'standard';
    $periods = array();
    $bncRate = null;
    $schedule = totalreglementsRateSchedule($form['regime_fiscal'] === 'CIPAV');
    $schedule[$end] = null;
    ksort($schedule);
    foreach ($schedule as $boundary => $nextRate) {
        if ($start < $boundary) {
            $rates = array('taux_vente' => $bncRate === null ? null : 12.30,
                'taux_service' => ($bnc || $bncRate === null) ? $bncRate : 21.20,
                'formation_prof' => $bnc ? 0.20 : ($form['regime_fiscal'] === 'ARTISAN' ? 0.30 : 0.10),
                'taxe_cci_vente' => $cci ? 0.015 : 0.0,
                'taxe_cci_prestation' => $cci ? 0.044 : 0.0);
            foreach ($rates as $key => $default) {
                if ($form[$key] !== '' && ($cci || strpos($key, 'taxe_cci_') !== 0)) {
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
function totalreglementsAllocateCents(array $totals)
{
    ksort($totals, SORT_NUMERIC);
    $cents = $remainders = array();
    foreach ($totals as $type => $total) {
        $exact = round($total * 100, 6);
        $cents[$type] = (int) round($exact);
        $remainders[$type] = round($exact - $cents[$type], 6);
    }
    $difference = (int) round(array_sum($totals) * 100) - array_sum($cents);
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

/** Reconcile actual receipts, then allocate only amounts linked to invoices. */
function totalreglementsReport($db, $entities, $deposits, array $periods)
{
    $start = $db->escape($periods[0]['start']);
    $end = $db->escape($periods[count($periods) - 1]['end']);
    $payments = totalreglementsReceipts($db, $entities, $start, $end);
    $ids = array();
    foreach ($payments as $payment) {
        $ids += $payment['invoices'];
    }
    $profiles = totalreglementsInvoiceProfiles($db, $entities, array_keys($ids), $start, $deposits);
    $cents = $charges = array(0 => 0, 1 => 0);
    $parts = $issues = $used = array();
    $cash = $allocated = $cci = $i = 0;
    $available = true;
    foreach ($payments as $payment) {
        while (isset($periods[$i + 1]) && $payment['date'] >= $periods[$i]['end']) {
            $i++;
        }
        $cash += $payment['amount'];
        $assigned = (int) round(array_sum($payment['invoices']) * 100);
        $allocated += $assigned;
        if ($payment['missing'] || $assigned !== $payment['amount']) {
            $issues[] = array($payment['ref'], implode(', ', $payment['refs']), $payment['missing'] ? 'Facture absente ou inaccessible' : 'Affectation incorrecte',
                $payment['amount'], $assigned);
        }
        foreach ($payment['invoices'] as $id => $amount) {
            if (!isset($profiles[$id])) {
                throw new RuntimeException('Facture introuvable pendant le rapprochement.');
            }
            $profile = $profiles[$id];
            foreach ($profile['deposits'] as $depositId) {
                $used[$id][$depositId] = $profile['ref'];
            }
            if ($profile['warnings'] && $amount != 0) {
                $issues[] = array($payment['ref'], $profile['ref'], implode(', ', $profile['warnings']),
                    $payment['amount'], (int) round($amount * 100));
            }
            $before = totalreglementsPaidCents($profile, $profile['paid']);
            $profiles[$id]['paid'] += $amount;
            $after = totalreglementsPaidCents($profile, $profiles[$id]['paid']);
            foreach ($after as $type => $value) {
                $delta = $value - $before[$type];
                $cents[$type] = ($cents[$type] ?? 0) + $delta;
                $parts[$type][$i] = ($parts[$type][$i] ?? 0) + $delta;
            }
        }
    }
    foreach ($parts as $type => $amounts) {
        if ($type === -1) {
            continue;
        }
        $base = 0;
        foreach ($amounts as $index => $amount) {
            $rates = $periods[$index]['rates'];
            $rate = $rates[$type === 0 ? 'taux_vente' : 'taux_service'];
            if ($rate === null && $amount !== 0) {
                $available = false;
                continue;
            }
            $base += $amount * (int) round(($rate + $rates['formation_prof']) * 1000);
            $cci += $amount * (int) round($rates[$type === 0 ? 'taxe_cci_vente' : 'taxe_cci_prestation'] * 1000);
        }
        $charges[$type] = (int) round($base / 100000);
    }
    return array('cash' => $cash, 'allocated' => $allocated, 'categories' => $cents,
        'charges' => $available && !$issues ? $charges : null, 'ratesAvailable' => $available,
        'cci' => $available && !$issues ? (int) round($cci / 100000) : null,
        'difference' => $cash - $allocated, 'issues' => $issues, 'deposits' => $used);
}
