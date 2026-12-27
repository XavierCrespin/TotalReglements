<?php

require '../../main.inc.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once __DIR__.'/lib/totalreglements.cash.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php';
require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';

// A global turnover report must not expose other customers to external users.
$canReadAll = method_exists($user, 'hasRight')
    ? $user->hasRight('facture', 'lire') && $user->hasRight('societe', 'client', 'voir')
    : !empty($user->rights->facture->lire) && !empty($user->rights->societe->client->voir);
if (!empty($user->socid) || (empty($user->admin) && !$canReadAll)) {
    accessforbidden();
}

$langs->load("totalreglements@totalreglements");

llxHeader('', 'Total des règlements');

$submitted = $_SERVER['REQUEST_METHOD'] === 'POST';
$trValues = totalreglementsFormValues($submitted ? $_POST : array(), (int) date('Y'), $errors);
$regime_fiscal = $trValues['regime_fiscal'];
$profiles = array('BIC' => 'BIC commercial', 'ARTISAN' => 'BIC artisanal', 'BNC' => 'BNC hors Cipav', 'CIPAV' => 'BNC Cipav');
$withCci = $regime_fiscal === 'BIC' && $trValues['cci'] === 'standard';
$modes = array('trimestriel' => 'Trimestre', 'mensuel' => 'Mois', 'annuel' => 'Année entière', 'libre' => 'Dates libres');
$months = array(1 => 'Janvier', 'Février', 'Mars', 'Avril', 'Mai', 'Juin', 'Juillet', 'Août', 'Septembre', 'Octobre', 'Novembre', 'Décembre');
$quarters = array(1 => '1er trimestre (janvier à mars)', '2e trimestre (avril à juin)', '3e trimestre (juillet à septembre)', '4e trimestre (octobre à décembre)');
$rateLabels = array('taux_vente' => 'Cotisations sur le négoce', 'taux_service' => 'Cotisations sur les services',
    'formation_prof' => 'Formation professionnelle', 'taxe_cci_vente' => 'CCI sur le négoce', 'taxe_cci_prestation' => 'CCI sur les services');
$trSelect = function ($name, $label, $choices) use ($trValues) {
    echo '<label for="'.$name.'">'.$label.'</label> <select name="'.$name.'" id="'.$name.'">';
    foreach ($choices as $key => $text) {
        echo '<option value="'.$key.'"'.($trValues[$name] === $key ? ' selected' : '').'>'.dol_escape_htmltag($text).'</option>';
    }
    echo '</select> ';
};
$formatRate = function ($value) {
    return $value === null ? 'À renseigner' : rtrim(rtrim(number_format($value, 3, ',', ''), '0'), ',').' %';
};
list($startDate, $endDate) = totalreglementsPeriod($trValues);
$periods = totalreglementsRatePeriods($startDate, $endDate, $trValues);
$autoForm = array_merge($trValues, array_fill_keys(array_keys($rateLabels), ''));
$defaults = totalreglementsRatePeriods($startDate, $endDate, $autoForm);
$showDates = function ($start, $end) {
    return date('d/m/Y', strtotime($start)).' au '.date('d/m/Y', strtotime($end.' -1 day'));
};

echo '<form method="post" id="tr-calcul"><input type="hidden" name="token" value="'.dol_escape_htmltag(newToken()).'">';
echo '<p>';
$trSelect('periodicite', 'Période', $modes);
echo '<span id="tr-annee"><label for="annee">Année</label> <input type="number" name="annee" id="annee" min="2000" max="2100" value="'.$trValues['annee'].'" required></span> ';
echo '<span id="tr-trimestriel">';
$trSelect('trimestre', 'Trimestre', $quarters);
echo '</span><span id="tr-mensuel">';
$trSelect('mois', 'Mois', $months);
echo '</span><span id="tr-libre">';
foreach (array('debut' => 'Du', 'fin' => 'au (inclus)') as $name => $label) {
    echo '<label for="'.$name.'">'.$label.'</label> <input type="date" name="'.$name.'" id="'.$name.'" min="2000-01-01" max="2100-12-31" value="'.dol_escape_htmltag($trValues[$name]).'" required> ';
}
echo '</span></p><p>';
$trSelect('regime_fiscal', 'Profil', $profiles);
echo '<span id="tr-cci-mode">';
$trSelect('cci', 'Taxe CCI', array('standard' => 'Applicable', 'exonere' => 'Exonération'));
echo '</span></p><p id="tr-cci-help">Vérifiez votre exonération de CCI, notamment en début d’activité ou si votre CA de référence ne dépasse pas 5 000 €. Le module ne connaît pas votre historique fiscal.</p>';
echo '<p id="tr-cma">Profil artisanal hors taxes de chambre de métiers et de double immatriculation. Vérifiez ces taxes séparément.</p>';
echo '<details id="tr-taux" open>
    <summary>Taux de cotisation et frais</summary>
    <p>Laissez un champ vide pour suivre le barème. Un taux personnalisé reste actif si vous changez les dates ou le régime.</p>
    <p>Barème standard 2023–2026 en métropole, hors Acre. Choisissez un seul profil pour les services de la période.
    Adaptez les taux à votre activité et indiquez 0 en cas d’exonération.</p>
    <table class="noborder"><tr class="liste_titre"><th>Rubrique</th><th>Par défaut</th><th>Taux personnalisé (%)</th></tr>';
foreach ($rateLabels as $key => $label) {
    $values = array_unique(array_map(function ($period) use ($key, $formatRate) {
        return $formatRate($period['rates'][$key]);
    }, $defaults));
    echo '<tr'.(strpos($key, 'taxe_cci_') === 0 ? ' class="tr-cci"' : '').'><td><label for="'.$key.'">'.$label.'</label></td>
        <td id="def-'.$key.'">'.implode(' / ', $values).'</td>
        <td><input type="number" min="0" max="100" step="0.001" placeholder="Auto" id="'.$key.'" name="'.$key.'" value="'.dol_escape_htmltag($trValues[$key]).'"></td></tr>';
}
echo '</table><p><button type="button" class="button" id="tr-reset">Rétablir les taux par défaut</button></p></details>
    <p>Taux officiels sur Service Public Entreprendre ·
    <a href="https://entreprendre.service-public.gouv.fr/vosdroits/F37353" target="_blank" rel="noopener noreferrer">Cotisations sociales</a> ·
    <a href="https://entreprendre.service-public.gouv.fr/vosdroits/F23459" target="_blank" rel="noopener noreferrer">Formation</a> ·
    <a href="https://entreprendre.service-public.gouv.fr/vosdroits/F37483" target="_blank" rel="noopener noreferrer">Chambres consulaires</a></p>
    <input type="submit" class="button" value="Calculer"></form>';

// Fournir au formulaire le même barème que celui utilisé par le calcul serveur.
$tables = array();
$autoForm['cci'] = 'standard';
foreach (array_keys($profiles) as $regime) {
    $autoForm['regime_fiscal'] = $regime;
    $tables[$regime] = totalreglementsRatePeriods('2000-01-01', '2101-01-01', $autoForm);
}
?>
<script nonce="<?php echo function_exists('getNonce') ? dol_escape_htmltag(getNonce()) : ''; ?>">
(function () {
    const form = document.getElementById('tr-calcul');
    const fields = form.elements;
    const schedules = <?php echo json_encode($tables); ?>;
    const rateFields = Object.keys(schedules.BIC[0].rates);
    function showGroup(group, show) {
        group.hidden = !show;
        group.querySelectorAll('input,select').forEach(field => field.disabled = !show);
    }
    function refresh() {
        const mode = fields.periodicite.value;
        const regime = fields.regime_fiscal.value;
        showGroup(document.getElementById('tr-annee'), mode !== 'libre');
        ['mensuel', 'trimestriel', 'libre'].forEach(name => showGroup(document.getElementById('tr-' + name), mode === name));
        showGroup(document.getElementById('tr-cci-mode'), regime === 'BIC');
        document.getElementById('tr-cci-help').hidden = regime !== 'BIC';
        document.getElementById('tr-cma').hidden = regime !== 'ARTISAN';
        form.querySelectorAll('.tr-cci').forEach(row => showGroup(row, regime === 'BIC' && fields.cci.value === 'standard'));
        const month = mode === 'mensuel' ? Number(fields.mois.value) : mode === 'trimestriel' ? 3 * fields.trimestre.value - 2 : 1;
        const count = mode === 'mensuel' ? 1 : mode === 'trimestriel' ? 3 : 12;
        const date = m => fields.annee.value + '-' + String(m).padStart(2, '0') + '-01';
        const start = mode === 'libre' ? fields.debut.value : date(month);
        const last = mode === 'libre' ? fields.fin.value : date(month + count - 1);
        const periods = schedules[regime].filter(p => start < p.end && last >= p.start);
        rateFields.forEach(name => {
            const rates = periods.map(p => p.rates[name] === null ? 'À renseigner' : p.rates[name].toLocaleString('fr-FR') + ' %');
            document.getElementById('def-' + name).textContent = [...new Set(rates)].join(' / ') || '—';
        });
    }
    document.getElementById('tr-reset').addEventListener('click', () => {
        rateFields.forEach(name => fields[name].value = '');
        refresh();
    });
    form.addEventListener('input', refresh);
    form.addEventListener('change', refresh);
    refresh();
})();
</script>
<?php
if ($submitted && $errors) {
    foreach (array_unique($errors) as $error) {
        echo '<p class="error">'.dol_escape_htmltag($error).'</p>';
    }
} elseif ($submitted) {
    // Chaque minuit est converti séparément pour les changements d’heure.
    $dbDate = function ($date) use ($db) {
        list($year, $month, $day) = array_map('intval', explode('-', $date));
        return $db->idate(dol_mktime(0, 0, 0, $month, $day, $year, 'tzuserrel'));
    };
    $queryPeriods = $periods;
    foreach ($periods as $i => $period) {
        $queryPeriods[$i]['start'] = $dbDate($period['start']);
        $queryPeriods[$i]['end'] = $dbDate($period['end']);
    }
    try {
        $deposit_profiles = totalreglementsLoadDeposits($db, getEntity('invoice'));
        $report = totalreglementsReport($db, getEntity('invoice'), $deposit_profiles, $queryPeriods);
    } catch (Exception $e) {
        dol_syslog('TotalReglements: '.$e->getMessage(), LOG_ERR);
        echo '<p class="error">Impossible de vérifier le total des règlements et leur répartition. Calcul interrompu.</p>';
        llxFooter();
        $db->close();
        return;
    }
    $money = function ($cents) {
        return number_format($cents / 100, 2, ',', ' ').' €';
    };
    $cash = $report['cash'];
    $charges = $report['charges'];
    $categories = $report['categories'];
    $turnover = array_sum($categories);
    $incomplete = !empty($report['issues']);
    echo '<h3>Du '.$showDates($startDate, $endDate).'</h3>';
    echo '<p><strong>Règlements Dolibarr TTC · '.$money($cash).'</strong> · Affectés aux factures TTC · '.$money($report['allocated']).'</p>';
    if ($incomplete) {
        echo '<p class="warning">'.img_warning().' Bilan incomplet. Vérifiez les règlements ci-dessous avant toute déclaration. Les charges sont suspendues.</p>';
        echo '<table class="noborder centpercent"><tr class="liste_titre"><th>Règlement</th><th>Facture</th><th>À vérifier</th><th>Réglé TTC</th><th>Affecté TTC</th></tr>';
        foreach ($report['issues'] as $issue) {
            echo '<tr><td>'.dol_escape_htmltag($issue[0]).'</td><td>'.dol_escape_htmltag($issue[1]).'</td>'
                .'<td>'.dol_escape_htmltag($issue[2]).'</td><td>'.$money($issue[3]).'</td><td>'.$money($issue[4]).'</td></tr>';
        }
        echo '</table>';
    } else {
        echo '<p><strong>CA global encaissé HT · '.$money($turnover).'</strong></p>';
    }
    if (!$report['ratesAvailable']) {
        echo '<p class="warning">Barème indisponible pour une partie de la période. Renseignez les taux personnalisés pour estimer les charges.</p>';
    }
    echo '<table class="noborder centpercent"><tr class="liste_titre">
        <th>Activité</th><th class="right">'.($incomplete ? 'Montant provisoire' : 'CA encaissé HT').'</th><th class="right">Part du CA global</th><th class="right">Charges estimées</th></tr>';
    foreach (array(0 => 'Négoce (produits)', 1 => 'Services', -1 => 'Non ventilé') as $type => $label) {
        if (!isset($categories[$type])) {
            continue;
        }
        $amount = $categories[$type];
        $share = !$incomplete && $turnover ? number_format(100 * $amount / $turnover, 2, ',', ' ').' %' : '—';
        $cost = isset($charges[$type]) ? $money($charges[$type]) : '—';
        echo '<tr><td>'.$label.'</td><td class="right">'.$money($amount).'</td><td class="right">'.$share.'</td><td class="right">'.$cost.'</td></tr>';
    }
    if ($withCci && $charges !== null) {
        echo '<tr><td>Frais de CCI</td><td></td><td></td><td class="right">'.$money($report['cci']).'</td></tr>';
    }
    $totalCharge = $charges !== null && !$incomplete ? $money(array_sum($charges) + $report['cci']) : '—';
    echo '<tr class="liste_total"><td>Total HT</td><td class="right">'.($incomplete ? '—' : $money($turnover)).'</td>
        <td class="right">'.($turnover && !$incomplete ? '100 %' : '—').'</td><td class="right">'.$totalCharge.'</td></tr></table>';
    echo '<p>Écart entre règlements et affectations TTC · '.$money($report['difference']).'</p>';
    if ($regime_fiscal === 'BIC' && !$withCci) {
        echo '<p>Exonération de CCI sélectionnée pour cette période.</p>';
    }
    echo '<details><summary>Taux appliqués en '.dol_escape_htmltag($profiles[$regime_fiscal]).'</summary>';
    foreach ($periods as $period) {
        echo '<p><strong>Du '.$showDates($period['start'], $period['end']).'</strong></p><ul>';
        foreach ($rateLabels as $key => $label) {
            if (!$withCci && strpos($key, 'taxe_cci_') === 0) {
                continue;
            }
            $source = $trValues[$key] === '' ? 'par défaut' : 'personnalisé';
            echo '<li>'.$label.' · '.$formatRate($period['rates'][$key]).' ('.$source.')</li>';
        }
        echo '</ul>';
    }
    echo '</details>';

    if ($report['deposits']) {
        echo '<h3>Répartition des acomptes</h3>';
        echo '<p>Seuls les règlements constituent de nouveaux encaissements. Les déductions reprennent la répartition des acomptes.</p>';
        echo '<table class="noborder"><tr class="liste_titre">'
            .'<th>Facture réglée</th><th>Acompte</th><th>Origine de la répartition</th><th>Répartition</th></tr>';
        $labels = array(-1 => 'Non ventilé', 0 => 'Produits', 1 => 'Services');
        foreach ($report['deposits'] as $deductions) {
            foreach ($deductions as $id => $invoiceRef) {
                $deposit = $deposit_profiles[$id];
                $source = $deposit['global'] ? implode(', ', array_column($deposit['origins'], 'ref')) : 'Lignes de l’acompte';
                $breakdown = array();
                foreach ($deposit['weights'] as $type => $weight) {
                    $breakdown[] = $labels[$type].' '.number_format($weight * 100, 2, ',', ' ').' %';
                }
                echo '<tr><td>'.dol_escape_htmltag($invoiceRef).'</td>'
                    .'<td>'.dol_escape_htmltag($deposit['ref']).'</td>'
                    .'<td>'.dol_escape_htmltag($source !== '' ? $source : 'Origine introuvable').'</td>'
                    .'<td>'.dol_escape_htmltag(implode(' · ', $breakdown)).'</td></tr>';
            }
        }
        echo '</table>';
    }
}

llxFooter();
$db->close();
