# Extension WordPress `cgt-wp-calendar` — Union Locale CGT Foix Haute-Ariège

Extension calendrier sur mesure, rapide et souveraine conçue pour le site officiel de l'**Union Locale CGT Foix Haute-Ariège** (`https://cgt-fha.fr/`), en remplacement de *The Events Calendar*.

Elle est pensée pour offrir une lecture fluide aux salarié·e·s et syndiqué·e·s sur le site web, une saisie en moins de 30 secondes dans l'administration WordPress, une mise à jour en un clic depuis **GitHub Releases**, des exports ouverts (`.ics`, CSV) et une API REST prête pour l'écosystème UL CGT (`cgt-wp-theme`, `cgt-wp-sondages`, `cgt-wp-mailer`, `cgt-mobile-app`).

---

## Fonctionnalités principales

- **Affichage en colonnes par mois :** vue structurée façon tableau mensuel (*Novembre*, *Décembre*, *Janvier*…), bascule instantanée vers une vue *Liste*, filtres en direct par type d'évènement, public (*Public* / *Syndiqué·e·s*) et recherche texte insensible aux accents.
- **Vignette d'évènement interactive :** ouverture instantanée en modale accessible `<dialog>` au clic (et page dédiée `/evenement/...` partageable avec SEO Schema.org `Event`) reprenant l'image ou le fond rouge CGT, le bloc *Jour et Heure*, les badges *Type* et *Public / Syndiqué·e·s*, le descriptif, le lieu avec lien carte, l'encart optionnel **Document joint (Tract PDF) / Lien externe**, et l'export calendrier **`.ics`**.
- **Pont natif `cgt-wp-sondages` & Inscriptions (3 modes) :** au choix pour chaque évènement :
  - *Automatique / Campagne `cgt-wp-sondages`* : détecte automatiquement toute campagne liée via `cgt_calendar_event_registration` ou permet de sélectionner une campagne ouverte en lecture seule (`cgt_sondages_get_open_campaigns()`), avec places restantes et liste d'attente en direct (sans aucune dépendance bloquante si `cgt-wp-sondages` est désactivé) ;
  - *Lien externe libre* (URL manuelle, Framaforms, `mailto:`, `tel:`) ;
  - *Aucune inscription*.
- **Récurrence légère & balises d'anniversaire dynamiques :** répétition hebdomadaire, mensuelle ou annuelle à la volée sans duplication de post (intervalle, fin par date ou nombre d'occurrences, dates exclues `EXDATE`, sélection d'une occurrence sur la page détail via `?occurrence=YYYY-MM-DD`), champ optionnel *Année d'origine* (`_cgt_cal_origin_year`), boutons-pilules d'insertion rapide (`{anniv}`, `{anniv_f}`, `{ans}`, `{origine}`, `{annee}`) et aperçu en direct JS. Résolution appliquée partout : vues calendrier, fiche détail, SEO, API REST, Push et export `.ics` (VEVENT individuels par occurrence si une balise dynamique est utilisée, sinon `RRULE` + `EXDATE`).
- **Administration rapide & épurée :** tableau récapitulatif triable (compatible Yoast SEO), vues *À venir* / *Passés* / *Avec inscriptions*, bouton **« Dupliquer » en 1 clic**, fiche d'édition unique avec lieux favoris de l'UL pré-enregistrés en 1 clic (*Espace Sabart*, *Bourse du Travail Foix*, *Allées de Villote*, *Préfecture*).
- **Performance SQL & Zéro dépendance :** table d'index temporelle indexée (`cgt_cal_index`) sans jointure lente `wp_postmeta`, chargement conditionnel strict des CSS/JS, zéro jQuery, zéro CDN externe (conforme RGPD) et aucune étape de compilation requise.
- **API REST & Notifications Push Mobile :** namespace `/wp-json/cgt-calendar/v1/` (manifeste, évènements paginés, synchro différentielle hors-ligne, abonnement Push) et moteur Push asynchrone via `WP-Cron` (connecteur **Firebase FCM HTTP v1** natif + **Webhook JSON signé HMAC-SHA256**).

---

## Installation

1. Téléchargez la dernière archive prête à l'emploi depuis **GitHub Releases** (`https://github.com/Union-Locale-CGT-Foix-Haute-Ariege/cgt-wp-calendar/releases/latest/download/cgt-wp-calendar.zip`) ou clonez le dépôt dans `wp-content/plugins/` :
   ```bash
   git clone https://github.com/Union-Locale-CGT-Foix-Haute-Ariege/cgt-wp-calendar.git cgt-wp-calendar
   ```
2. Dans l'administration WordPress, rendez-vous dans **Extensions > Extensions installées** et activez **CGT Foix Haute-Ariège — Calendrier Militant**.
3. À l'activation, l'extension crée automatiquement :
   - Les 3 tables SQL optimisées (`cgt_cal_index`, `cgt_cal_push_devices`, `cgt_cal_push_logs`) ;
   - Les 7 types d'évènement syndicaux par défaut (si la taxonomie est vide) ;
   - La page `/calendrier/` avec le shortcode `[cgt_calendar]` (si elle n'existe pas encore, sans jamais écraser une page existante).
4. Configurez vos préférences dans **Calendrier > Réglages**.

---

## Intégration avec `cgt-wp-theme` & Shortcodes

L'extension se branche nativement sur les hooks prévus dans `cgt-wp-theme` :
- **`cgt_fha_after_local_news`** (page d'accueil) : affiche automatiquement les prochains rendez-vous militants sous les actualités locales (activable/désactivable dans **Calendrier > Réglages**).
- **`cgt_fha_after_page_content`** & **`template_include`** : affiche le plateau pleine largeur (`1160px`) sur la page `/calendrier/` et des fiches `/evenement/<slug>/` alignées sur l'en-tête sombre du thème.

### Shortcodes disponibles (utilisables sur n'importe quelle page ou article)
- `[cgt_calendar]` — Affiche le plateau complet en colonnes par mois.
  - Attributs optionnels : `months="3"` (`1` à `12`), `view="columns"` (`columns` ou `list`), `type="greve-manifestation"`.
  - Paramètres URL supportés : `?cgt_month=YYYY-MM`, `?cgt_past=1`, `?cgt_type=<slug>`.
- `[cgt_upcoming_events count="3"]` — Affiche une grille compacte des prochains évènements.
  - Attributs optionnels : `count="3"` (`1` à `6`), `title="Prochains rendez-vous"`.

---

## Guide rapide Roundcube, Agendas `.ics` & Rapports

### Abonnement calendrier (`.ics` RFC 5545) & Roundcube
- **Flux global d'abonnement (prochains évènements, max 100) :** `https://cgt-fha.fr/?cgt_ics=feed` (filtrable par type : `?cgt_ics=feed&type=greve-manifestation`). Compatible **Roundcube** (plugin Calendar / CalDAV par URL), **Thunderbird**, **Nextcloud Calendar**, **Apple Calendar** et **Google Agenda**.
- **Fichier unitaire d'un évènement :** `https://cgt-fha.fr/?cgt_ics=event&id=<ID>` (ou `&occurrence=YYYY-MM-DD` pour une occurrence récurrente précise ; bouton « Ajouter au calendrier (.ics) » présent sur chaque vignette et utilisable en lien direct dans les e-mails Roundcube).
- **Cartes HTML dans les infolettres Roundcube / `cgt-wp-mailer` :** utiliser le gabarit *table-based* inline documenté dans [docs/INTEGRATIONS_GUIDE.md](docs/INTEGRATIONS_GUIDE.md#3-intégration-avec-le-futur-cgt-wp-mailer-roundcube--newsletters) pour garantir un rendu identique dans Roundcube, Thunderbird et webmails.

### Aperçu des rapports & exports
- **Inscriptions & Sondages :** gérés nativement par l'extension sœur **`cgt-wp-sondages`** (proches, menus, liste d'attente, rapports A4, émargement, export CSV).
- **Suivi Push (*Calendrier > Appli Mobile & Push*) :** compteur d'appareils actifs par plateforme (`android`, `kmp`, `ios`) et fournisseur (`fcm`, `webhook`), outil d'envoi de test immédiat et historique des 30 derniers envois (`queued`, `sent`, `partial`, `failed`, `skipped`).
- **SEO Schema.org :** balisage JSON-LD `@type: Event` injecté automatiquement sur chaque fiche `/evenement/<slug>/` (avec titre et dates résolus par occurrence).

---

## Mise à jour en un clic depuis WordPress (GitHub Releases)

Le module `includes/class-cgt-cal-github-updater.php` fonctionne sans jeton API via l'API publique **GitHub Releases** :

1. **Détection automatique :** WordPress vérifie périodiquement (cache transient de 6 heures, ou immédiatement via **Calendrier > Réglages > Maintenance & GitHub**, le lien **Vérifier les mises à jour** dans **Extensions**, ou **Tableau de bord > Mises à jour > Vérifier à nouveau**) la dernière Release publiée sur `https://api.github.com/repos/Union-Locale-CGT-Foix-Haute-Ariege/cgt-wp-calendar/releases/latest`.
2. **Installation transparente :** l'asset `cgt-wp-calendar.zip` attaché à la Release est téléchargé en priorité (avec dossier racine `cgt-wp-calendar/` et filet de sécurité `upgrader_source_selection`), et les notes de version de la Release s'affichent dans la modale « Voir les détails » de WordPress.
3. **Préservation stricte des données :** aucune mise à jour n'écrase vos évènements, inscriptions, abonnés Push ou réglages (`wp_options`).

### Publier une nouvelle version sur GitHub Releases

1. Modifiez le code de l'extension et testez vos changements (`php -l`, tests fonctionnels).
2. Incrémentez le numéro de version dans :
   - l'en-tête `Version:` de `cgt-wp-calendar.php` ;
   - la constante `CGT_CAL_VERSION` dans `cgt-wp-calendar.php` (et `CGT_CAL_DB_VERSION` uniquement si le schéma SQL évolue) ;
   - la ligne `Stable tag:` et le journal `== Changelog ==` de `readme.txt`.
3. Poussez votre commit sur `main` :
   ```bash
   git add .
   git commit -m "Release vX.Y.Z : description de la mise à jour"
   git push github main
   ```
4. Générez l'archive propre `dist/cgt-wp-calendar.zip` (chemins POSIX `/`, dossier parent `cgt-wp-calendar/`, sans `.git/`, `docs/`, `AGENTS.md`, `dist/`) puis publiez la Release GitHub :
   ```bash
   gh release create vX.Y.Z dist/cgt-wp-calendar.zip --repo Union-Locale-CGT-Foix-Haute-Ariege/cgt-wp-calendar --title "vX.Y.Z — Titre" --notes "Notes de version"
   ```
5. Dans WordPress (**Calendrier > Réglages > Maintenance & GitHub**, **Extensions** ou **Tableau de bord > Mises à jour**), cliquez sur **Mettre à jour**.

---

## Documentation technique (`docs/`) & Référentiel Agents IA

Cette documentation standardisée est conçue pour être lue directement par de futurs agents IA (ou copiée dans le dossier `ressources/docs/` des autres dépôts de l'UL) :

| Document | Contenu principal |
| :--- | :--- |
| [AGENTS.md](AGENTS.md) | Règles strictes d'architecture, sécurité WordPress, périmètre fonctionnel et release GitHub. |
| [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) | Carte des fichiers/classes PHP, absence de `assets/vendor/`, schéma SQL complet des 3 tables, méta/options/transients, schémas JSON exacts (`EventDto`, settings, Push) et diagrammes de séquence Mermaid. |
| [docs/HOOKS_AND_FILTERS.md](docs/HOOKS_AND_FILTERS.md) | Actions/filtres émis (`cgt_calendar_event_registration`, `cgt_cal_ics_expansion_window`), hooks WP, `cgt-wp-theme` & `cgt-wp-sondages` consommés, endpoints `admin-post`, WP-Cron et catalogue complet des classes/méthodes publiques PHP. |
| [docs/API_REST_CONTRACT.md](docs/API_REST_CONTRACT.md) | Spécification complète des 8 routes `/wp-json/cgt-calendar/v1/*`, codes HTTP & `WP_Error`, anti-spam, payloads Push et modèles Kotlin `@Serializable`. |
| [docs/INTEGRATIONS_GUIDE.md](docs/INTEGRATIONS_GUIDE.md) | Guides et snippets prêts à coller avec `cgt-wp-theme`, `cgt-wp-sondages`, `cgt-wp-mailer` (cartes HTML Roundcube), `cgt-mobile-app` et alertes Nextcloud Talk / Webhook. |
| [docs/EVOLUTION_GUIDE.md](docs/EVOLUTION_GUIDE.md) | Procédures pas-à-pas pour ajouter une métadonnée, un export, un connecteur Push, un hook, une migration SQL versionnée (`CGT_CAL_DB_VERSION`) et checklist pré-release. |
| [docs/MOBILE_API_AND_PUSH.md](docs/MOBILE_API_AND_PUSH.md) | Synthèse historique Mobile & Push *(complétée par `docs/API_REST_CONTRACT.md`)*. |
