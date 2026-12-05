# GUIDE D'ÉVOLUTION & MAINTENANCE — `cgt-wp-calendar`

> **Version documentée :** `1.1.0` • **Schéma SQL :** `1.1.0`  
> Mode d'emploi pas-à-pas destiné aux futurs agents IA et développeurs devant faire évoluer `cgt-wp-calendar` **sans régression**, **sans étape de compilation (no-build)** et **sans perte de données en production**.

---

## 1. RÈGLES D'OR AVANT TOUTE MODIFICATION

1. **Zéro build, zéro dépendance tierce :** ne jamais introduire React/JSX compilé, `npm`, Composer/`vendor/` ni jQuery/CDN externes. Tout doit rester exécutable en PHP ≥ `8.0`, CSS natif et JS Vanilla ES6 (`defer`).
2. **Ne jamais écraser les données existantes :**
   - Tous les réglages sont lus via `CGT_Cal_Settings::get_all()` (`wp_parse_args()`). Ajouter une clé dans `get_defaults()` suffit pour qu'elle prenne effet sans migration destructive.
   - Ne jamais réinitialiser `cgt_cal_settings`, `cgt_cal_push_secrets`, les CPT `cgt_event`, les termes `cgt_event_type` ou les tables SQL lors d'une mise à jour.
3. **Maintenir le contrat unique `EventDto` :** le front-office, le SEO, le `.ics` et l'API REST consomment tous `CGT_Cal_Event_Service::get_event_dto()`. Toute nouvelle donnée publique doit être ajoutée à ce DTO plutôt que lue à part dans un gabarit ou un contrôleur REST.
4. **Sécurité systématique :** `if ( ! defined( 'ABSPATH' ) ) { exit; }`, `$wpdb->prepare()`, nonces + `current_user_can()` en admin, `esc_html`/`esc_attr`/`esc_url`/`wp_kses_post` à l'affichage.

---

## 2. AJOUTER UNE NOUVELLE MÉTADONNÉE D'ÉVÈNEMENT (BOUT EN BOUT)

Exemple : ajout d'un champ optionnel `_cgt_cal_accessibility` (accessibilité PMR / LSF).

1. **Déclarer la méta REST** dans [`CGT_Cal_Post_Type::register_meta_fields()`](../includes/class-cgt-cal-post-type.php#L126-L186) :
   - Ajouter la clé dans `$string_keys` (ou `$int_keys` pour un booléen/entier) pour qu'elle soit enregistrée via `register_post_meta()` avec `auth_callback` restreint à `edit_posts`.
2. **Afficher et sauvegarder dans la métabox** ([`includes/admin/class-cgt-cal-admin-metabox.php`](../includes/admin/class-cgt-cal-admin-metabox.php)) :
   - Lire `get_post_meta( $post_id, '_cgt_cal_accessibility', true )` dans `render_meta_box()` ;
   - Assainir et persister dans `save_meta()` (`sanitize_text_field( wp_unslash( $_POST[...] ) )`).
3. **Propager lors de la duplication en 1 clic** dans [`CGT_Cal_Admin_List::handle_duplicate_event()`](../includes/admin/class-cgt-cal-admin-list.php#L426-L453) :
   - Ajouter `'_cgt_cal_accessibility'` au tableau `$meta_keys`.
4. **Exposer dans le DTO unifié** dans [`CGT_Cal_Event_Service::get_event_dto()`](../includes/class-cgt-cal-event-service.php#L384-L507) :
   - Ajouter la clé au tableau retourné (en conservant une valeur par défaut sûre pour les évènements existants qui n'ont pas encore cette méta).
   - Mettre à jour `CGT_Cal_REST_Events_Controller::get_item_schema()` si besoin et documenter le nouveau champ dans `docs/API_REST_CONTRACT.md` (avec `@SerialName` optionnel ou valeur par défaut côté Kotlin pour la rétrocompatibilité mobile !).
5. **Afficher en front** dans [`templates/partials/event-vignette.php`](../templates/partials/event-vignette.php) (et/ou `CGT_Cal_Frontend::render_compact_card()`).
6. *(Uniquement si filtrable en SQL dans `query_events()`)* : ajouter la colonne à `cgt_cal_index` via une migration versionnée (voir Section 7) et la renseigner dans `CGT_Cal_Post_Type::sync_event_index()`.

---

## 3. AJOUTER UN LIEU FAVORI OU UN TYPE D'ÉVÈNEMENT PAR DÉFAUT

### 3.1 Nouveau lieu favori par défaut
- Ajouter l'entrée (`name`, `address`, `map_url`) dans `CGT_Cal_Settings::get_defaults()['preset_locations']` (`includes/class-cgt-cal-settings.php:43-64`).
- **Attention :** les sites ayant déjà enregistré `cgt_cal_settings` en base conservent leur propre liste `preset_locations` (car `wp_parse_args()` fusionne uniquement les clés de premier niveau). Pour injecter un nouveau lieu chez les sites existants, passer par une fonction de migration ponctuelle vérifiant `name` sans supprimer les choix de l'utilisateur.

### 3.2 Nouveau type d'évènement par défaut
- `CGT_Cal_Activator::seed_default_event_types()` (`includes/class-cgt-cal-activator.php:177-239`) ne s'exécute que si **aucun** terme `cgt_event_type` n'existe encore (`! empty( $existing )`).
- Pour un ajout sur de nouvelles installations : ajouter au tableau `$defaults` dans `seed_default_event_types()`.
- Pour ajouter un terme sur des installations existantes sans écraser les termes renommés : vérifier `term_exists( $slug, CGT_Cal_Post_Type::TAXONOMY )` dans une routine de migration versionnée.

---

## 4. AJOUTER UN NOUVEL EXPORT OU RAPPORT

### 4.1 Ajouter un nouvel endpoint d'export `admin_post_*`
1. Enregistrer `add_action( 'admin_post_cgt_cal_<mon_export>', array( __CLASS__, 'handle_<mon_export>' ) );` dans `CGT_Cal_Admin_Pages::init()`.
2. Générer le lien avec `wp_nonce_url( admin_url( 'admin-post.php?action=cgt_cal_<mon_export>' ), 'cgt_cal_<mon_export>' )`.
3. Dans le handler : vérifier `current_user_can( 'edit_posts' )` (ou `'manage_options'`), appeler `check_admin_referer( 'cgt_cal_<mon_export>' )`, envoyer `nocache_headers()` puis le flux et terminer par `exit`.
4. Si le format est CSV : conserver le BOM UTF-8 (`"\xEF\xBB\xBF"`), le séparateur `;` et neutraliser les préfixes de formules (`=`, `+`, `-`, `@`, `\t`).

---

## 5. AJOUTER UN NOUVEAU CONNECTEUR PUSH (EX. NEXTCLOUD TALK NATIF)

Le sous-système Push est découpé proprement dans `includes/push/` :

1. **Créer la classe connecteur** `includes/push/class-cgt-cal-push-<provider>.php` (ex. `CGT_Cal_Push_Nextcloud`) sur le modèle de [`class-cgt-cal-push-webhook.php`](../includes/push/class-cgt-cal-push-webhook.php) :
   - `public static function is_configured(): bool`
   - `public static function send_batch(...) : array` (toujours avec `timeout` court ≤ 8s via `wp_remote_post()`).
2. **Charger la classe** dans `cgt-wp-calendar.php` (`require_once CGT_CAL_PATH . 'includes/push/...'`).
3. **Ajouter les réglages** dans `CGT_Cal_Settings::get_defaults()` / `save()` (et `get_secret_defaults()` / `save_secrets()` si token/mot de passe) puis les champs dans l'onglet `push` de `CGT_Cal_Admin_Pages::render_settings_page()`.
4. **Orchestrer l'envoi** dans [`CGT_Cal_Push_Service::dispatch_log()`](../includes/push/class-cgt-cal-push-service.php#L262-L375) en ajoutant le résumé au tableau `$summary` (ex. `'Nextcloud:OK'`).
5. *(Si ciblage d'appareils individuels)* : mettre à jour la liste blanche `$provider` dans `CGT_Cal_Push_Service::register_device()` et `CGT_Cal_REST_Push_Controller::register_routes()`.

---

## 6. HOOKS PERSONNALISÉS (`cgt_calendar_*` / `cgt_cal_*`)

`cgt-wp-calendar` v1.1.0 expose les filtres `cgt_calendar_event_registration` (pont `cgt-wp-sondages`) et `cgt_cal_ics_expansion_window` (fenêtre `.ics` des balises dynamiques). Pour de futures extensions :

| Emplacement | Hook recommandé | Signature / Payload |
| :--- | :--- | :--- |
| `CGT_Cal_Event_Service::get_event_dto()` | `apply_filters( 'cgt_cal_event_dto', $dto, $post_id )` | Enrichissement global du `EventDto` (web + REST). |
| `CGT_Cal_Frontend::render_compact_card()` | `do_action( 'cgt_cal_card_footer', $event )` | Injection d'un bouton/badge sous la carte agenda. |
| `templates/partials/event-vignette.php` | `do_action( 'cgt_cal_vignette_after_registration', $ev, $in_modal )` | Bloc complémentaire sous le bouton d'inscription dans la vignette. |

*(Penser à mettre à jour `docs/HOOKS_AND_FILTERS.md` dès qu'un de ces hooks est effectivement ajouté au code PHP.)*

---

## 7. ÉCRIRE UNE MIGRATION DE BASE DE DONNÉES VERSIONNÉE (`CGT_CAL_DB_VERSION`)

Le mécanisme de migration automatique s'appuie sur `CGT_CAL_DB_VERSION` (`cgt-wp-calendar.php:28`) et [`CGT_Cal_Activator::maybe_upgrade()`](../includes/class-cgt-cal-activator.php#L77-L89) appelé à chaque `plugins_loaded` :

### 7.1 Procédure sans perte de données

1. **Incrémenter `CGT_CAL_DB_VERSION`** dans `cgt-wp-calendar.php` (ex. `'1.0.0'` → `'1.1.0'`).
2. **Mettre à jour `create_tables()`** dans `includes/class-cgt-cal-activator.php` avec la nouvelle structure SQL compatible `dbDelta()` :
   - **Règles strictes `dbDelta()` de WordPress :**
     - Chaque champ sur sa propre ligne ;
     - **Deux espaces** entre `PRIMARY KEY` et `(colonne)` : `PRIMARY KEY  (id)` ;
     - Toujours utiliser `KEY` (pas `INDEX`) ;
     - Ne pas renommer une colonne directement via `dbDelta` (utiliser une migration explicite `ALTER TABLE` conditionnelle ci-dessous).
3. **Ajouter la migration incrémentale dans `maybe_upgrade()`** via `version_compare()` :

```php
public static function maybe_upgrade(): void {
    $stored_version = (string) get_option( 'cgt_cal_db_version', '' );
    if ( CGT_CAL_DB_VERSION === $stored_version ) {
        return;
    }

    self::create_tables();

    // Exemple de migration incrémentale non destructive vers 1.1.0 :
    if ( '' !== $stored_version && version_compare( $stored_version, '1.1.0', '<' ) ) {
        // Exécuter les requêtes de rétro-remplissage / backfill en $wpdb->prepare() ici.
    }

    update_option( 'cgt_cal_db_version', CGT_CAL_DB_VERSION, true );
    if ( false === get_option( 'cgt_cal_last_changed', false ) ) {
        update_option( 'cgt_cal_last_changed', (string) microtime( true ), true );
    }
    CGT_Cal_Post_Type::rebuild_full_index();
}
```

4. **Si une nouvelle table SQL est ajoutée :** l'ajouter aussi à `$cgt_cal_tables` dans [`uninstall.php`](../uninstall.php#L41-L46) (protégé par `delete_data_on_uninstall`).

---

## 8. CHECKLIST AVANT CHAQUE RELEASE GITHUB

Avant de publier une nouvelle version `vX.Y.Z` :

1. **Qualité & syntaxe PHP :**
   - Vérifier la syntaxe sur tous les fichiers (`php -l`) et s'assurer que `declare(strict_types=1);` et `if ( ! defined( 'ABSPATH' ) ) { exit; }` sont présents.
   - Vérifier qu'aucun `var_dump`, `error_log` de debug ou chemin serveur absolu en dur n'a été laissé.
2. **Sécurité WordPress :**
   - Toutes les requêtes SQL dynamiques passent par `$wpdb->prepare()` ;
   - Toutes les routes REST ont `permission_callback`, `sanitize_callback`, `validate_callback` ;
   - Toutes les mutations admin vérifient `current_user_can()` + `check_admin_referer()` / `wp_verify_nonce()` ;
   - Toutes les sorties HTML sont échappées (`esc_html`, `esc_attr`, `esc_url`, `wp_kses_post`).
3. **Synchronisation des numéros de version :**
   - `Version:` et `CGT_CAL_VERSION` dans `cgt-wp-calendar.php` ;
   - `CGT_CAL_DB_VERSION` dans `cgt-wp-calendar.php` *(uniquement si le schéma SQL change)* ;
   - `Stable tag:` et section `== Changelog ==` dans `readme.txt` ;
   - Bandeau de version dans `docs/*.md` si le contrat d'architecture, hooks ou REST a évolué.
4. **Commit & push sur `main` :**
   ```bash
   git add .
   git commit -m "Release vX.Y.Z : description synthétique"
   git push github main
   ```
5. **Générer l'archive propre `dist/cgt-wp-calendar.zip` :**
   - Dossier racine unique `cgt-wp-calendar/` ;
   - **Chemins POSIX `/`** (impératif sous Windows : ne pas utiliser `Compress-Archive` qui produit parfois des `\` incompatibles avec certains dézippeurs Linux — utiliser `zip` ou Python `zipfile` avec `arcname` en `/`) ;
   - **Exclure :** `.git/`, `.gitignore`, `docs/`, `AGENTS.md`, `dist/`, `blueprint.json`, `*.zip`, `.vscode/`, `.idea/`.
   - **Inclure :** `cgt-wp-calendar.php`, `uninstall.php`, `README.md`, `readme.txt`, `assets/`, `includes/`, `templates/` *(et `languages/` s'il existe)*.
6. **Publier la GitHub Release :**
   ```bash
   gh release create vX.Y.Z dist/cgt-wp-calendar.zip \
     --repo Union-Locale-CGT-Foix-Haute-Ariege/cgt-wp-calendar \
     --title "vX.Y.Z — Titre de la version" \
     --notes "Notes de version en Markdown"
   ```
7. **Vérification post-publication :**
   - Dans WordPress (**Calendrier > Réglages > Maintenance & GitHub**), cliquer sur **Vérifier les mises à jour sur GitHub maintenant**, vérifier que `vX.Y.Z` et l'asset `cgt-wp-calendar.zip` sont détectés, tester la modale *« Voir les détails »* puis la mise à jour en 1 clic.
