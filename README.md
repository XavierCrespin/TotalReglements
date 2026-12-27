# TOTALREGLEMENTS POUR [DOLIBARR ERP & CRM](https://www.dolibarr.org)

## Fonctionnalités

TotalReglements aide les micro-entrepreneurs à rapprocher leurs règlements clients Dolibarr et à estimer les cotisations sur le chiffre d’affaires encaissé. Il distingue le négoce et les services selon les types des lignes de facture. Contrôlez les types saisis, notamment sur les lignes libres. Le module ne déduit pas la nature fiscale d’une prestation de son libellé.

Le bilan global est réservé aux administrateurs internes et aux utilisateurs internes disposant des droits de lecture des factures et de consultation de tous les clients.

### Périodes et chiffre d’affaires

Sélectionnez un mois, un trimestre, une année civile ou deux dates incluses. Le module compte chaque règlement TTC une seule fois à sa date de paiement. Il compare le montant enregistré dans Dolibarr à la somme des affectations aux factures du périmètre autorisé. Les écarts restent visibles individuellement, même si leur somme est nulle. Un règlement sans facture, un écart ou une activité indéterminée suspend l’estimation des charges.

Le CA global et les parts par activité sont exprimés hors taxes. Les paiements partiels suivent la proportion des lignes HT dans le solde TTC de la facture après déductions. L’arrondi des montants cumulés par facture permet de retrouver le bilan annuel en additionnant les périodes d’une année à données constantes. Les estimations de charges sont arrondies au centime et peuvent différer des montants appelés par l’Urssaf.

### Taux de cotisation et frais

Le formulaire affiche les taux par défaut et accepte un taux personnalisé par rubrique, avec trois décimales au maximum. Un champ vide suit le barème. La valeur 0 désactive la rubrique. La saisie s’applique à toute la période affichée et reste dans le formulaire jusqu’à sa réinitialisation ou à l’ouverture d’une nouvelle page. Elle ne modifie pas la configuration de Dolibarr.

Le calcul automatique couvre 2023 à 2026 pour les profils standards en métropole, hors Acre. Les profils disponibles sont BIC commercial, BIC artisanal, BNC hors Cipav et BNC Cipav. Un seul profil s’applique aux services de la période. Si le taux change pendant la période, le module distingue les règlements selon leur date. Hors barème, le CA reste consultable et les taux de base manquants doivent être saisis pour estimer les charges. En BIC commercial, vérifiez l’option d’exonération de CCI pour la période choisie. Le module ne détermine pas automatiquement votre éligibilité. Le profil artisanal ne comprend pas les taxes de chambre de métiers ni celles de double immatriculation.

Sources officielles sur Service Public Entreprendre · [Cotisations sociales](https://entreprendre.service-public.gouv.fr/vosdroits/F37353), [formation professionnelle](https://entreprendre.service-public.gouv.fr/vosdroits/F23459), [taxes consulaires](https://entreprendre.service-public.gouv.fr/vosdroits/F37483). Historique des taux BNC et Cipav · [Urssaf](https://www.urssaf.fr/accueil/actualites/taux-cotisations-autoentrepeneur.html), [décret de 2024](https://www.legifrance.gouv.fr/eli/decret/2024/5/30/2024-484/jo/texte) et [mise à jour de 2026](https://entreprendre.service-public.gouv.fr/actualites/A18823).

### Acomptes, avoirs et remises

Les lignes globales d’acompte générées par Dolibarr (`(DEPOSIT)`) peuvent porter le type technique « produit », même pour une prestation de service. Le module utilise alors la répartition des lignes du devis ou de la commande liés à l’acompte. Les lignes de montant nul sont ignorées dans cette répartition. Un acompte détaillé conserve les types de ses propres lignes.

Le module déduit l’acompte ou l’avoir de la facture finale selon les activités du document source. Il tient compte des lignes négatives et des crédits imputés directement sur le solde. Une même déduction ne compte qu’une fois et ne crée aucun encaissement. Un remboursement enregistré comme règlement négatif diminue le montant encaissé.

Une remise technique sur une seule activité suit cette activité. Une déduction sans affectation identifiable sur une facture mixte demande une vérification. La répartition s’appuie sur les documents disponibles lors du calcul. Une modification ultérieure du devis ou des crédits peut donc modifier le résultat d’une période passée.

Une ligne globale sans document d’origine identifiable, ou liée à plusieurs documents d’origine, reste « Non ventilé ». Le module ne modifie aucune facture, aucun règlement ni aucun devis.

Pour installer cette correction, mettre à jour `totalreglementsindex.php` et `lib/totalreglements.cash.lib.php` dans le module. Aucune migration de base ni réactivation du module n’est nécessaire.

### Vérification des calculs

Les tests utilisent des données fictives dans une base SQLite en mémoire. Exécutez la commande suivante avec PHP et `pdo_sqlite`.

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
