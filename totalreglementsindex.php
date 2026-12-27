<?php

require '../../main.inc.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once __DIR__.'/lib/totalreglements.cash.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php';
require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';

$langs->load("totalreglements@totalreglements");

llxHeader('', 'Total des règlements');

$submitted = $_SERVER['REQUEST_METHOD'] === 'POST';
$trValues = totalreglementsFormValues($submitted ? $_POST : array(), (int) date('Y'), $errors);
$regime_fiscal = $trValues['regime_fiscal'];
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
$trSelect('regime_fiscal', 'Régime fiscal', array('BIC' => 'BIC', 'BNC' => 'BNC'));
echo '</p><details id="tr-taux" open>
    <summary>Taux de cotisation et frais</summary>
    <p>Laissez un champ vide pour suivre le barème. Un taux personnalisé reste actif si vous changez les dates ou le régime.</p>
    <p>Barème standard 2023–2026 en métropole, hors Acre. Profil commercial en BIC et libéral hors Cipav en BNC.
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
foreach (array('BIC', 'BNC') as $regime) {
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
        form.querySelectorAll('.tr-cci').forEach(row => showGroup(row, regime === 'BIC'));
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
    $date_debut = $db->escape($queryPeriods[0]['start']);
    $date_fin_exclusive = $db->escape($queryPeriods[count($queryPeriods) - 1]['end']);
    try {
        $deposit_profiles = totalreglementsLoadDeposits($db, getEntity('invoice'));
        $cash_lines_sql = totalreglementsCashLinesSql($deposit_profiles);
        $report = totalreglementsReport($db, getEntity('invoice'), $cash_lines_sql, $queryPeriods);
    } catch (Exception $e) {
        dol_syslog('TotalReglements: '.$e->getMessage(), LOG_ERR);
        echo '<p class="error">Impossible de vérifier le total des règlements et leur répartition. Calcul interrompu.</p>';
        llxFooter();
        $db->close();
        return;
    }
    $ecart_paiements = $report['difference'] / 100;

    $sql_rapprochement = "SELECT p.ref AS paiement_ref,
                p.datep,
                f.ref AS facture_ref,
                pf.amount AS montant_reglement,
                COALESCE(fl.total_lignes, 0) AS total_lignes,
                f.total_ttc AS total_facture,
                COALESCE(v.total_ventile, 0) AS total_ventile,
                (pf.amount - COALESCE(v.total_ventile, 0)) AS ecart
            FROM ".MAIN_DB_PREFIX."paiement p
            JOIN ".MAIN_DB_PREFIX."paiement_facture pf ON p.rowid = pf.fk_paiement
            JOIN ".MAIN_DB_PREFIX."facture f ON pf.fk_facture = f.rowid
            LEFT JOIN (
                SELECT fk_facture, SUM(total_ttc) AS total_lignes
                FROM ".MAIN_DB_PREFIX."facturedet
                GROUP BY fk_facture
            ) fl ON fl.fk_facture = f.rowid
            LEFT JOIN (
                SELECT pf2.fk_paiement,
                    pf2.fk_facture,
                    SUM(CASE
                        WHEN fl2.total_lignes IS NULL OR fl2.total_lignes = 0 THEN 0
                        ELSE pf2.amount * fd2.total_ttc / fl2.total_lignes
                    END) AS total_ventile
                FROM ".MAIN_DB_PREFIX."paiement_facture pf2
                JOIN ".MAIN_DB_PREFIX."facturedet fd2 ON fd2.fk_facture = pf2.fk_facture
                JOIN (
                    SELECT fk_facture, SUM(total_ttc) AS total_lignes
                    FROM ".MAIN_DB_PREFIX."facturedet
                    GROUP BY fk_facture
                ) fl2 ON fl2.fk_facture = pf2.fk_facture
                GROUP BY pf2.fk_paiement, pf2.fk_facture
            ) v ON v.fk_paiement = p.rowid AND v.fk_facture = f.rowid
            WHERE p.datep >= '".$date_debut."'
            AND p.datep < '".$date_fin_exclusive."'
            AND f.entity IN (".getEntity('invoice').")
            HAVING ABS(ecart) > 0.005
            ORDER BY p.datep, p.ref";

    $sql_ecarts_factures = "SELECT p.ref AS paiement_ref,
                p.datep,
                f.ref AS facture_ref,
                pf.amount AS montant_reglement,
                COALESCE(fl.total_lignes, 0) AS total_lignes,
                f.total_ttc AS total_facture,
                (f.total_ttc - COALESCE(fl.total_lignes, 0)) AS ecart_facture
            FROM ".MAIN_DB_PREFIX."paiement p
            JOIN ".MAIN_DB_PREFIX."paiement_facture pf ON p.rowid = pf.fk_paiement
            JOIN ".MAIN_DB_PREFIX."facture f ON pf.fk_facture = f.rowid
            LEFT JOIN (
                SELECT fk_facture, SUM(total_ttc) AS total_lignes
                FROM ".MAIN_DB_PREFIX."facturedet
                GROUP BY fk_facture
            ) fl ON fl.fk_facture = f.rowid
            WHERE p.datep >= '".$date_debut."'
            AND p.datep < '".$date_fin_exclusive."'
            AND f.entity IN (".getEntity('invoice').")
            AND ABS(f.total_ttc - COALESCE(fl.total_lignes, 0)) > 0.005
            ORDER BY p.datep, p.ref";

    $money = function ($cents) {
        return number_format($cents / 100, 2, ',', ' ').' €';
    };
    $cash = $report['cash'];
    $charges = $report['charges'];
    $categories = $report['categories'];
    $incomplete = !empty($categories[-1]) || $report['difference'] !== 0;
    echo '<h3>Du '.$showDates($startDate, $endDate).'</h3>';
    echo '<p><strong>CA global encaissé · '.$money($cash).'</strong></p>';
    if ($report['difference'] !== 0) {
        echo '<p class="error">'.img_warning().' Écart entre règlements et répartition de '.$money($report['difference']).'. Vérifiez les règlements ci-dessous.</p>';
    }
    if (!empty($categories[-1])) {
        echo '<p class="warning">'.img_warning().' '.$money($categories[-1]).' à classer avant de calculer le total des charges.</p>';
    }
    if ($charges === null) {
        echo '<p class="warning">Barème indisponible pour une partie de la période. Renseignez les taux personnalisés pour estimer les charges.</p>';
    }
    echo '<table class="noborder centpercent"><tr class="liste_titre">
        <th>Activité</th><th class="right">CA encaissé</th><th class="right">Part du CA global</th><th class="right">Charges estimées</th></tr>';
    foreach (array(0 => 'Négoce (produits)', 1 => 'Services', -1 => 'Non ventilé') as $type => $label) {
        if (!isset($categories[$type])) {
            continue;
        }
        $amount = $categories[$type];
        $share = $cash ? number_format(100 * $amount / $cash, 2, ',', ' ').' %' : '—';
        $cost = isset($charges[$type]) ? $money($charges[$type]) : '—';
        echo '<tr><td>'.$label.'</td><td class="right">'.$money($amount).'</td><td class="right">'.$share.'</td><td class="right">'.$cost.'</td></tr>';
    }
    if ($regime_fiscal === 'BIC' && $charges !== null) {
        echo '<tr><td>Frais de CCI</td><td></td><td></td><td class="right">'.$money($report['cci']).'</td></tr>';
    }
    $totalCharge = $charges !== null && !$incomplete ? $money(array_sum($charges) + $report['cci']) : '—';
    echo '<tr class="liste_total"><td>Total</td><td class="right">'.$money($cash).'</td>
        <td class="right">'.($cash && !$report['difference'] ? '100 %' : '—').'</td><td class="right">'.$totalCharge.'</td></tr></table>';
    echo '<p>Écart règlements / CA ventilé · '.$money($report['difference']).'</p>';
    echo '<details><summary>Taux appliqués en '.dol_escape_htmltag($regime_fiscal).'</summary>';
    foreach ($periods as $period) {
        echo '<p><strong>Du '.$showDates($period['start'], $period['end']).'</strong></p><ul>';
        foreach ($rateLabels as $key => $label) {
            if ($regime_fiscal === 'BNC' && strpos($key, 'taxe_cci_') === 0) {
                continue;
            }
            $source = $trValues[$key] === '' ? 'par défaut' : 'personnalisé';
            echo '<li>'.$label.' · '.$formatRate($period['rates'][$key]).' ('.$source.')</li>';
        }
        echo '</ul>';
    }
    echo '</details>';

    // Display the classification used for deposits received or deducted in this period.
    $sql_deposits_period = "SELECT DISTINCT f.ref AS facture_ref, acompte.rowid AS deposit_id
        FROM ".MAIN_DB_PREFIX."paiement p
        JOIN ".MAIN_DB_PREFIX."paiement_facture pf ON pf.fk_paiement = p.rowid
        JOIN ".MAIN_DB_PREFIX."facture f ON f.rowid = pf.fk_facture
        LEFT JOIN ".MAIN_DB_PREFIX."facturedet fd ON fd.fk_facture = f.rowid
        LEFT JOIN ".MAIN_DB_PREFIX."societe_remise_except re ON re.rowid = fd.fk_remise_except
        JOIN ".MAIN_DB_PREFIX."facture acompte
            ON acompte.rowid = CASE WHEN f.type = 3 THEN f.rowid ELSE re.fk_facture_source END
            AND acompte.type = 3 AND acompte.entity IN (".getEntity('invoice').")
        WHERE p.datep >= '".$date_debut."' AND p.datep < '".$date_fin_exclusive."'
            AND f.entity IN (".getEntity('invoice').")
        ORDER BY f.ref, acompte.rowid";
    $resql_deposits = $db->query($sql_deposits_period);
    if (!$resql_deposits) {
        echo '<p class="error">Impossible d’afficher le détail des acomptes : '
            .dol_escape_htmltag($db->lasterror()).'</p>';
    } elseif ($db->num_rows($resql_deposits) > 0) {
        echo '<h3>Répartition des acomptes :</h3>';
        echo '<p>Les lignes globales d’acompte reprennent la répartition du devis ou de la commande liés. '
            .'Leur déduction sur une facture reprend la même répartition. '
            .'Seuls les nouveaux règlements sont comptés comme encaissements.</p>';
        echo '<table class="noborder"><tr class="liste_titre">'
            .'<th>Facture réglée</th><th>Acompte</th><th>Origine de la répartition</th><th>Répartition</th></tr>';
        while ($row = $db->fetch_object($resql_deposits)) {
            $deposit = $deposit_profiles[(int) $row->deposit_id];
            $source_refs = array_column($deposit['origins'], 'ref');
            $source = $deposit['global'] ? implode(', ', $source_refs) : 'Lignes de l’acompte';
            $labels = array(-1 => 'Non ventilé', 0 => 'Produits', 1 => 'Services');
            $breakdown = array();
            foreach ($deposit['weights'] as $type => $weight) {
                $breakdown[] = $labels[$type].' : '.number_format($weight * 100, 2, ',', ' ').' %';
            }
            echo '<tr><td>'.dol_escape_htmltag($row->facture_ref).'</td>'
                .'<td>'.dol_escape_htmltag($deposit['ref']).'</td>'
                .'<td>'.dol_escape_htmltag($source !== '' ? $source : 'Origine introuvable').'</td>'
                .'<td>'.dol_escape_htmltag(implode(' ; ', $breakdown)).'</td></tr>';
        }
        echo '</table>';
    }

	$resql_ecarts_factures = $db->query($sql_ecarts_factures);
	if($resql_ecarts_factures && $db->num_rows($resql_ecarts_factures) > 0) {
		echo '<h3>Factures avec écart entre total facture et lignes :</h3>';
		echo '<table class="noborder">
				<tr class="liste_titre">
					<th>Règlement</th>
					<th>Date</th>
					<th>Facture</th>
					<th>Montant réglé</th>
					<th>Total lignes facture</th>
					<th>Total facture</th>
					<th>Écart facture</th>
				</tr>';
		while($obj_ecart_facture = $db->fetch_object($resql_ecarts_factures)) {
			echo '<tr>
					<td>' . dol_escape_htmltag($obj_ecart_facture->paiement_ref) . '</td>
					<td>' . dol_print_date($db->jdate($obj_ecart_facture->datep), 'dayhour') . '</td>
					<td>' . dol_escape_htmltag($obj_ecart_facture->facture_ref) . '</td>
					<td>' . price($obj_ecart_facture->montant_reglement) . ' €</td>
					<td>' . price($obj_ecart_facture->total_lignes) . ' €</td>
					<td>' . price($obj_ecart_facture->total_facture) . ' €</td>
					<td>' . price($obj_ecart_facture->ecart_facture) . ' €</td>
				  </tr>';
		}
		echo '</table>';
	}

	if(abs($ecart_paiements) > 0.005) {
		$resql_rapprochement = $db->query($sql_rapprochement);
		if($resql_rapprochement) {
			echo '<h3>Rapprochement à vérifier :</h3>';
			echo '<table class="noborder">
					<tr class="liste_titre">
						<th>Règlement</th>
						<th>Date</th>
						<th>Facture</th>
						<th>Montant réglé</th>
						<th>Total lignes facture</th>
						<th>Total facture</th>
						<th>Montant ventilé</th>
						<th>Écart</th>
					</tr>';
			while($obj_rapprochement = $db->fetch_object($resql_rapprochement)) {
				echo '<tr>
						<td>' . dol_escape_htmltag($obj_rapprochement->paiement_ref) . '</td>
						<td>' . dol_print_date($db->jdate($obj_rapprochement->datep), 'dayhour') . '</td>
						<td>' . dol_escape_htmltag($obj_rapprochement->facture_ref) . '</td>
						<td>' . price($obj_rapprochement->montant_reglement) . ' €</td>
						<td>' . price($obj_rapprochement->total_lignes) . ' €</td>
						<td>' . price($obj_rapprochement->total_facture) . ' €</td>
						<td>' . price($obj_rapprochement->total_ventile) . ' €</td>
						<td>' . price($obj_rapprochement->ecart) . ' €</td>
					  </tr>';
			}
			echo '</table>';
		}
	}
}

llxFooter();
$db->close();
