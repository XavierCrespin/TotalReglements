# TOTALREGLEMENTS POUR [DOLIBARR ERP & CRM](https://www.dolibarr.org)

## Fonctionnalités

Ce module est conçu pour les autoentrepreneurs et en particulier ceux sous le régime BIC qui ont une obligation de déclarer à l'URSSAF séparément le chiffre d'affaire des prestations de service commerciales ou artisanales et la vente de marchandise.

Pour les autoentrepreneurs sous le régime BIC, ce module permet d'analyser et de répartir les règlements selon la nature de l'activité exercée pour chaque ligne de chaque facture saisie et réglée. Il collecte automatiquement dans l'ensemble des règlements la part correspondant aux prestations de services (commerciales ou artisanales) et celle correspondant à la vente de marchandise (négoce). Cette distinction est essentielle pour calculer avec précision le montant des charges URSSAF et correctement renseigner votre déclaration de chiffre d'affaire, car les taux de cotisation diffèrent selon la nature de l'activité.

Pour les autoentrepreneurs sous le régime BNC il calcule également le montant des charges URSSAF, et le CA à déclarer.

Le module peut calculer ces montants sur une base trimestrielle ou mensuelle.

Pour que le calcul soit juste et conforme à vos obligations, vous devez saisir tous les reglements de vos factures en temps et en heure dans votre interface Dolibarr.

### Périodes et chiffre d’affaires

Sélectionnez un mois, un trimestre, une année civile ou deux dates incluses. Le bilan présente le total des règlements affectés aux factures, les montants du négoce et des services et leur part du total. Les sommes non ventilées sont indiquées séparément. Si le total est nul, aucune proportion n’est calculée.

### Taux de cotisation et frais

Le formulaire affiche les taux par défaut et accepte un taux personnalisé par rubrique, avec trois décimales au maximum. Un champ vide suit le barème. La valeur 0 désactive la rubrique. La saisie s’applique à toute la période affichée et reste dans le formulaire jusqu’à sa réinitialisation ou à l’ouverture d’une nouvelle page. Elle ne modifie pas la configuration de Dolibarr.

Le calcul automatique couvre 2023 à 2026 pour les profils standards en métropole, hors Acre. Le profil BIC suppose une activité commerciale et le profil BNC une activité libérale hors Cipav. Si le taux change pendant la période, le module distingue les règlements selon leur date. Hors barème, le CA reste consultable et les taux de base manquants doivent être saisis pour estimer les charges. Vérifiez la formation, les frais de chambre et les éventuelles exonérations selon votre situation.

Sources officielles sur Service Public Entreprendre · [Cotisations sociales](https://entreprendre.service-public.gouv.fr/vosdroits/F37353), [formation professionnelle](https://entreprendre.service-public.gouv.fr/vosdroits/F23459), [taxes consulaires](https://entreprendre.service-public.gouv.fr/vosdroits/F37483). Historique des taux BNC · [décret de 2024](https://www.legifrance.gouv.fr/eli/decret/2024/5/30/2024-484/jo/texte) et [mise à jour de 2026](https://entreprendre.service-public.gouv.fr/actualites/A18823).

### Acomptes

Les lignes globales d’acompte générées par Dolibarr (`(DEPOSIT)`) peuvent porter le type technique « produit », même pour une prestation de service. Le module utilise alors la répartition des lignes du devis ou de la commande liés à l’acompte. Les lignes de montant nul sont ignorées dans cette répartition. Un acompte détaillé conserve les types de ses propres lignes.

Lorsqu’un acompte est déduit sur une facture finale via un crédit Dolibarr, sa ligne négative reprend cette même répartition. Seuls les règlements effectivement enregistrés sont additionnés : la déduction ne constitue pas un nouvel encaissement. Un tableau présente les acomptes concernés et l’origine de leur répartition.

Une ligne globale sans document d’origine identifiable, ou liée à plusieurs documents d’origine, reste « Non ventilé ». Le module ne modifie aucune facture, aucun règlement ni aucun devis.

Pour installer cette correction, mettre à jour `totalreglementsindex.php` et ajouter `lib/totalreglements.cash.lib.php` dans le module. Aucune migration de base ni réactivation du module n’est nécessaire.

### Vérification des calculs

Les tests de répartition utilisent une base SQLite en mémoire et nécessitent PHP avec `pdo_sqlite` :

```shell
php test/cash_allocation.php
```

<!--
![Capture d'écran totalreglements](img/screenshot_totalreglements.png?raw=true "TotalReglements"){imgmd}
-->

D'autres modules externes sont disponibles sur [Dolistore.com](https://www.dolistore.com).

## 🔧 Compatibilité

### Versions Dolibarr supportées

- **Compatible :** Dolibarr **16.0** à **22.0+**
- **Testé et validé :** Dolibarr **18.0** à **22.0**
- **Compatibilité future :** Le module devrait fonctionner avec les versions ultérieures (23.0+) car il utilise uniquement des fonctions standard de l'API Dolibarr

### Prérequis techniques

- **PHP :** Version 7.1 ou supérieure
- **Dolibarr :** Version minimale 16.0
- **Base de données :** MySQL/MariaDB ou PostgreSQL (toutes versions compatibles avec Dolibarr)

### Notes de compatibilité

- Pour Dolibarr < 16.0 : Des adaptations du code seraient nécessaires
- Le module utilise les tables standard de Dolibarr (paiements, factures) qui restent stables entre les versions

## ⚠️ Avertissement et limitation de responsabilité

**CE MODULE EST FOURNI "EN L'ÉTAT", SANS GARANTIE D'AUCUNE SORTE.**

L'utilisation de ce module se fait sous votre entière responsabilité. L'auteur ne saurait être tenu responsable de toute erreur, inexactitude ou omission dans les calculs effectués par ce module, ni de leurs conséquences.

**Il est de votre responsabilité de :**
- Vérifier l'exactitude des calculs et des montants générés par le module
- Vous assurer de la conformité avec la réglementation fiscale et sociale en vigueur
- Contrôler vos déclarations avant de les transmettre aux organismes compétents (URSSAF, etc.)
- Consulter un expert-comptable ou un professionnel qualifié en cas de doute

**L'auteur décline toute responsabilité en cas de :**
- Erreurs dans les calculs de charges URSSAF ou de chiffre d'affaires
- Déclarations fiscales ou sociales incorrectes
- Pénalités, majorations ou redressements liés à l'utilisation du module
- Tout dommage direct ou indirect résultant de l'utilisation ou de l'impossibilité d'utiliser ce module

Chaque utilisateur reste seul responsable de ses obligations déclaratives et de la tenue de sa comptabilité conformément aux dispositions légales et réglementaires applicables.

## Traductions

Les traductions peuvent être complétées manuellement en éditant les fichiers dans les répertoires du module sous `langs`.

<!--
Ce module contient également un exemple de configuration pour Transifex, dans le répertoire caché [.tx](.tx), il est donc possible de gérer la traduction en utilisant ce service.

Pour plus d'informations, consultez la [documentation du traducteur](https://wiki.dolibarr.org/index.php/Translator_documentation).

Il existe un [projet Transifex](https://transifex.com/projects/p/dolibarr-module-template) pour ce module.
-->


## Installation

Prérequis : Vous devez avoir le logiciel Dolibarr ERP & CRM installé. Vous pouvez le télécharger depuis [Dolistore.org](https://www.dolibarr.org).
Vous pouvez également obtenir une instance prête à l'emploi dans le cloud sur https://saas.dolibarr.org


### Depuis le fichier ZIP et l'interface graphique

Si le module est un fichier zip prêt à être déployé, avec un nom `module_xxx-version.zip` (par exemple, lors du téléchargement depuis une marketplace comme [Dolistore](https://www.dolistore.com)),
allez dans le menu `Accueil > Configuration > Modules > Déployer un module externe` et téléchargez le fichier zip.

Note : Si cet écran vous indique qu'il n'y a pas de répertoire "custom", vérifiez que votre configuration est correcte :

<!--

- Dans le répertoire d'installation de Dolibarr, éditez le fichier `htdocs/conf/conf.php` et vérifiez que les lignes suivantes ne sont pas commentées :

    ```php
    //$dolibarr_main_url_root_alt ...
    //$dolibarr_main_document_root_alt ...
    ```

- Décommentez-les si nécessaire (supprimez le `//` au début) et attribuez la valeur appropriée selon votre installation Dolibarr

    Par exemple :

    - UNIX :
        ```php
        $dolibarr_main_url_root_alt = '/custom';
        $dolibarr_main_document_root_alt = '/var/www/Dolibarr/htdocs/custom';
        ```

    - Windows :
        ```php
        $dolibarr_main_url_root_alt = '/custom';
        $dolibarr_main_document_root_alt = 'C:/My Web Sites/Dolibarr/htdocs/custom';
        ```
-->

<!--

### Depuis un dépôt GIT

Clonez le dépôt dans `$dolibarr_main_document_root_alt/totalreglements`

```shell
cd ....../custom
git clone git@github.com:gitlogin/totalreglements.git totalreglements
```

-->

### Étapes finales

En utilisant votre navigateur :

  - Connectez-vous à Dolibarr en tant que super-administrateur
  - Allez dans "Configuration" > "Modules"
  - Vous devriez maintenant pouvoir trouver et activer le module



## Licences

### Code principal

GPLv3

### Documentation

Tous les textes et readme sont sous licence [GFDL](https://www.gnu.org/licenses/fdl-1.3.en.html).
