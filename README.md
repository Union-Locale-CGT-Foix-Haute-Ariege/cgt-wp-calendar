# Extension WordPress `cgt-wp-calendar` — Union Locale CGT Foix Haute-Ariège

Extension calendrier sur mesure, rapide et souveraine conçue pour le site officiel de l'**Union Locale CGT Foix Haute-Ariège** (`https://cgt-fha.fr/`), en remplacement de *The Events Calendar*.

Elle est pensée pour offrir une lecture fluide aux salarié·e·s et syndiqué·e·s sur le site web, une saisie en moins de 30 secondes dans l'administration WordPress, une mise à jour en un clic depuis **GitHub Releases** et une API REST prête pour la future application mobile **Android / Kotlin Multiplatform (KMP)**.

---

## Fonctionnalités principales

- **Affichage en colonnes par mois :** vue structurée façon tableau mensuel (*Novembre*, *Décembre*, *Janvier*…), bascule instantanée vers une vue *Liste*, filtres en direct par type d'évènement, public (*Public* / *Syndiqué·e·s*) et recherche texte insensible aux accents.
- **Vignette d'évènement interactive :** ouverture instantanée en modale accessible au clic (et page dédiée `/evenement/...` partageable avec SEO Schema.org `Event`) reprenant l'image ou le fond rouge CGT, le bloc *Jour et Heure*, les badges *Type* et *Public / Syndiqué·e·s*, le descriptif, le lieu avec lien carte, l'encart optionnel **Document joint (Tract PDF) / Lien externe**, et l'export calendrier **`.ics`** (unitaire et flux d'abonnement complet).
- **Inscriptions hybrides par évènement :** au choix pour chaque rendez-vous :
  - *Formulaire intégré* dans WordPress (compteur de places restantes, date limite, anti-doublon, alerte e-mail optionnelle, export CSV compatible Excel/LibreOffice, et soumission depuis l'application mobile) ;
  - *Lien externe* (vers `cgt-wp-forms`, Framaforms, `mailto:`, etc.).
- **Administration rapide & épurée :** tableau récapitulatif triable (compatible Yoast SEO), vues *À venir* / *Passés* / *Avec inscriptions*, bouton **« Dupliquer » en 1 clic**, fiche d'édition unique avec lieux favoris de l'UL pré-enregistrés en 1 clic (*Espace Sabart*, *Bourse du Travail Foix*, *Allées de Villote*, *Préfecture*).
- **Performance SQL & Zéro dépendance :** table d'index temporelle indexée (`cgt_cal_index`) sans jointure lente `wp_postmeta`, chargement conditionnel strict des CSS/JS, zéro jQuery, zéro CDN externe (conforme RGPD) et aucune étape de compilation requise.
- **API REST & Notifications Push Mobile :** namespace `/wp-json/cgt-calendar/v1/` (manifeste, synchro différentielle hors-ligne, inscription, abonnement Push) et moteur Push asynchrone via `WP-Cron` (connecteur **Firebase FCM HTTP v1** natif + **Webhook JSON signé HMAC-SHA256**).

---

## Installation

1. Téléchargez la dernière archive prête à l'emploi depuis **GitHub Releases** (`https://github.com/Union-Locale-CGT-Foix-Haute-Ariege/cgt-wp-calendar/releases/latest/download/cgt-wp-calendar.zip`) ou clonez le dépôt dans `wp-content/plugins/` :
   ```bash
   git clone https://github.com/Union-Locale-CGT-Foix-Haute-Ariege/cgt-wp-calendar.git cgt-wp-calendar
   ```
2. Dans l'administration WordPress, rendez-vous dans **Extensions > Extensions installées** et activez **CGT Foix Haute-Ariège — Calendrier Militant**.
3. À l'activation, l'extension crée automatiquement :
   - Les 4 tables SQL optimisées (`cgt_cal_index`, `cgt_cal_registrations`, `cgt_cal_push_devices`, `cgt_cal_push_logs`) ;
   - Les types d'évènement syndicaux par défaut (si la liste est vide) ;
   - La page `/calendrier/` avec le shortcode `[cgt_calendar]` (si elle n'existe pas encore, sans jamais écraser une page existante).
4. Configurez vos préférences dans **Calendrier > Réglages**.

---

## Intégration avec le thème `cgt-wp-theme` & Shortcodes

L'extension se branche nativement sur les hooks prévus dans `cgt-wp-theme` :
- **`cgt_fha_after_local_news`** (page d'accueil) : affiche automatiquement les prochains rendez-vous militants sous les actualités locales (activable/désactivable dans **Calendrier > Réglages**).
- **`cgt_fha_after_page_content`** & **`template_include`** : affiche le plateau pleine largeur (`1160px`) sur la page `/calendrier/` et des fiches `/evenement/<slug>/` alignées sur l'en-tête sombre du thème.

### Shortcodes disponibles (utilisables sur n'importe quelle page ou article)
- `[cgt_calendar]` — Affiche le plateau complet en colonnes par mois.
  - Attributs optionnels : `months="3"` (`1` à `12`), `view="columns"` (`columns` ou `list`), `type="greve-manifestation"`.
- `[cgt_upcoming_events count="3"]` — Affiche une grille compacte des prochains évènements.
  - Attributs optionnels : `count="3"`, `title="Prochains rendez-vous"`.

---

## Mise à jour en un clic depuis WordPress (GitHub Releases)

Le module `includes/class-cgt-cal-github-updater.php` fonctionne sans jeton API via l'API publique **GitHub Releases** :

1. **Détection automatique :** WordPress vérifie périodiquement (cache transient de 6 heures, ou immédiatement via **Calendrier > Réglages > Maintenance & GitHub**, le lien **Vérifier les mises à jour** dans **Extensions**, ou **Tableau de bord > Mises à jour > Vérifier à nouveau**) la dernière Release publiée sur `https://api.github.com/repos/Union-Locale-CGT-Foix-Haute-Ariege/cgt-wp-calendar/releases/latest`.
2. **Installation transparente :** l'asset `cgt-wp-calendar.zip` attaché à la Release est téléchargé en priorité (avec dossier racine `cgt-wp-calendar/` et filet de sécurité `upgrader_source_selection`), et les notes de version de la Release s'affichent dans la modale « Voir les détails » de WordPress.
3. **Préservation stricte des données :** aucune mise à jour n'écrase vos évènements, inscriptions, abonnés Push ou réglages (`wp_options`).

### Publier une nouvelle version sur GitHub Releases

1. Modifiez le code de l'extension et testez vos changements.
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

## Documentation technique & Application Mobile

- **Cahier des charges & architecture pour agents IA WordPress :** voir [AGENTS.md](AGENTS.md)
- **Spécification API REST, synchronisation hors-ligne & notifications Push (Android / KMP) :** voir [docs/MOBILE_API_AND_PUSH.md](docs/MOBILE_API_AND_PUSH.md)
