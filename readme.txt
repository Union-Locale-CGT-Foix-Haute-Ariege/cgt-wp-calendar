=== CGT Foix Haute-Ariège — Calendrier Militant ===
Contributors: ulcgtfha
Tags: calendar, events, rest-api, push-notifications, union
Requires at least: 6.4
Tested up to: 6.9
Requires PHP: 8.0
Stable tag: 1.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Extension calendrier rapide et souveraine pour l'Union Locale CGT Foix Haute-Ariège : colonnes par mois, récurrence & balises d'anniversaire dynamiques, pont natif cgt-wp-sondages, .ics, API REST et Push mobile.

== Description ==

`cgt-wp-calendar` remplace les solutions lourdes par un agenda syndical sur mesure, conçu pour fonctionner en parfaite harmonie avec le thème `cgt-wp-theme` et la future application mobile Android / Kotlin Multiplatform de l'Union Locale CGT Foix Haute-Ariège.

Principales fonctionnalités :
* Affichage en colonnes par mois (mode Roadmap/Kanban) ou en liste chronologique, avec filtres instantanés par type, public visé (Public / Syndiqué·e·s) et recherche texte.
* Vignette d'évènement en modale rapide et sur page dédiée `/evenement/...` avec balisage JSON-LD Schema.org `Event`.
* Support d'un document joint (tract PDF/affiche) ou lien externe et export calendrier RFC 5545 (`.ics`).
* Pont natif vers `cgt-wp-sondages` (détection automatique de campagne liée ou sélection en lecture seule) + lien externe libre ou désactivation.
* Récurrence légère (hebdomadaire, mensuelle, annuelle) avec balises d'anniversaire dynamiques (`{anniv}`, `{anniv_f}`, `{ans}`, `{origine}`, `{annee}`) et aperçu temps réel dans l'éditeur.
* Administration épurée avec duplication d'évènement en 1 clic et lieux favoris pré-enregistrés.
* API REST dédiée (`/wp-json/cgt-calendar/v1/`) avec synchronisation différentielle hors-ligne et notifications Push asynchrones (`WP-Cron`).
* Mises à jour en un clic depuis GitHub Releases sans perte de données.

== Installation ==

1. Téléversez le dossier `cgt-wp-calendar` dans `/wp-content/plugins/` ou installez l'archive `.zip` depuis **Extensions > Ajouter**.
2. Activez l'extension depuis le menu **Extensions** de WordPress.
3. Rendez-vous dans **Calendrier > Réglages** pour personnaliser l'affichage, vos lieux favoris et, lorsque votre application mobile sera prête, les connecteurs Push.

== External Services & Privacy ==

Cette extension fonctionne de manière autonome sans traceur ni CDN tiers. Selon la configuration choisie par l'administrateur :

1. **Mises à jour depuis GitHub Releases (`github.com`) :** l'extension interroge périodiquement `https://api.github.com/repos/Union-Locale-CGT-Foix-Haute-Ariege/cgt-wp-calendar/releases/latest` afin de détecter les nouvelles versions publiées par l'Union Locale. Aucune donnée personnelle n'est transmise.
2. **Notifications Push mobiles (optionnelles, désactivées par défaut) :**
   * Si le connecteur **Firebase Cloud Messaging (FCM HTTP v1)** est explicitement activé, l'extension s'authentifie auprès de `https://oauth2.googleapis.com/token` et transmet les notifications via `https://fcm.googleapis.com/v1/` aux jetons d'appareils volontairement enregistrés depuis l'application mobile.
   * Si le connecteur **Webhook JSON signé** est activé, les notifications sont transmises uniquement à l'URL souveraine configurée par l'administrateur.
3. **Protection anti-spam :** l'enregistrement de jetons Push utilise un hachage cryptographique temporaire (salé par `wp_salt('auth')`) en transient mémoire ; aucune adresse IP en clair n'est stockée en base de données.

== Changelog ==

= 1.1.0 =
* Suppression complète de l'ancien module d'inscription interne (sous-menu admin, formulaire front, AJAX, route REST `POST /events/{id}/register`, e-mail et table `cgt_cal_registrations`) via migration SQL versionnée idempotente (DB `1.1.0`).
* Pont natif vers `cgt-wp-sondages` (3 modes dans la métabox : Automatique / Campagne `cgt-wp-sondages`, Lien externe libre, Aucune inscription) avec résolution DTO en cascade (`cgt_calendar_event_registration` → campagne ouverte sélectionnée → URL externe), sans aucune dépendance bloquante si `cgt-wp-sondages` est désactivé.
* Ajout d'un moteur de récurrence léger (hebdomadaire, mensuelle, annuelle + intervalle + fin optionnelle) et des balises d'anniversaire dynamiques (`{anniv}`, `{anniv_f}`, `{ans}`, `{origine}`, `{annee}`), champ `_cgt_cal_origin_year`, pilules d'insertion rapide et aperçu JS en direct.
* Résolution des balises appliquée sur les vues calendrier, la page détail, le SEO, l'API REST, les notifications Push et l'export `.ics` (génération de `VEVENT` individuels par occurrence lorsqu'une balise dynamique est présente au lieu d'un `RRULE` unique).

= 1.0.2 =
* Migration du dépôt officiel et du système de mise à jour automatique en un clic vers GitHub Releases (`Update URI`, priorité à l'asset `cgt-wp-calendar.zip`, notes de version dans la modale WordPress, vérification manuelle directe dans l'administration et gestion du rate-limit API).

= 1.0.1 =
* Correction d'une erreur fatale HTTP 500 sur `GET /wp-json/cgt-calendar/v1/events` due au passage des 3 arguments REST de WordPress à `sanitize_title()` pour le paramètre `type`.
* Correction de l'ordre des paramètres préparés SQL (`$join_params` avant `$where_params`) dans `CGT_Cal_Event_Service::query_events()` lors du filtrage par `type`.

= 1.0.0 =
* Version initiale complète : CPT `cgt_event`, table indexée SQL, vue colonnes par mois, vignette modale et unitaire, inscriptions hybrides + export CSV, flux `.ics`, API REST mobile `/cgt-calendar/v1`, connecteurs Push FCM v1 & Webhook HMAC, mise à jour automatique 1-clic.
