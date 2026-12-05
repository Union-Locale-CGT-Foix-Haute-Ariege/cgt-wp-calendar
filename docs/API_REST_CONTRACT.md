# CONTRAT D'API REST — `cgt-wp-calendar`

> **Version documentée :** `1.1.0` • **Namespace REST :** `cgt-calendar/v1`  
> **Base URL (production) :** `https://cgt-fha.fr/wp-json/cgt-calendar/v1`  
> **Repli sans permaliens :** `https://cgt-fha.fr/?rest_route=/cgt-calendar/v1/...`  
> **Contrôleurs source :** `includes/rest/class-cgt-cal-rest-events-controller.php` & `includes/rest/class-cgt-cal-rest-push-controller.php`

*(Note : WordPress expose également les endpoints natifs du CPT via `/wp-json/wp/v2/cgt-events` et `/wp-json/wp/v2/cgt_event_type`, mais **toute application cliente (`cgt-mobile-app`, intégrations)** doit consommer exclusivement `/wp-json/cgt-calendar/v1/*` qui sert le DTO normalisé `EventDto` sans requête N+1.)*

---

## 1. TABLEAU RÉCAPITULATIF DES 8 ROUTES

| Méthode | Route | Permission | Rate-Limit IP | Succès HTTP | Rôle |
| :--- | :--- | :--- | :--- | :--- | :--- |
| `GET` | `/manifest` | Public (`__return_true`) | Non | `200 OK` | Manifeste léger, `events_generation`, types & état Push. |
| `GET` | `/events` | Public (`__return_true`) | Non | `200 OK` | Liste paginée d'`EventDto` (occurrences récurrentes dépliées et balises résolues) + `X-WP-Total` / `X-WP-TotalPages`. |
| `GET` | `/events/sync` | Public (`__return_true`) | Non | `200 OK` | Delta sync offline-first (`updated` + `deleted_ids`). |
| `GET` | `/events/{id}` | Public (`__return_true`) | Non | `200 OK` | Détail d'un `EventDto` unique (option `?occurrence=YYYY-MM-DD`, alias `?occ=`, liens `self` & `alternate`). |
| `GET` | `/types` | Public (`__return_true`) | Non | `200 OK` | Liste des types `cgt_event_type` avec `upcoming_count`. |
| `POST` | `/push/register` | Public + `X-CGT-App-Key` *(si activée)* | **30 req / 10 min** | `200 OK` | Enregistrement / rafraîchissement jeton appareil Push. |
| `POST` | `/push/unregister` | Public + `X-CGT-App-Key` *(si activée)* | **30 req / 10 min** | `200 OK` | Désactivation immédiate d'un terminal (`active = 0`). |
| `POST` | `/push/send` | Authentifié (`current_user_can('edit_posts')`) | Non | `202 Accepted` | Mise en file (ou envoi synchrone) d'une notification Push. |

*(Note v1.1.0 : la route `POST /events/{id}/register` a été supprimée avec l'ancien module d'inscription interne ; les inscriptions s'effectuent via `cgt-wp-sondages` (`/wp-json/ul-cgt/v1/sondages/{slug}/submit` ou `registration.registration_url`).)*

---

## 2. RÈGLES D'AUTHENTIFICATION, ANTI-SPAM & SÉCURITÉ

### 2.1 Clé applicative mobile (`X-CGT-App-Key`)
- Contrôlée sur `POST /push/register` et `POST /push/unregister` dans `CGT_Cal_REST_Push_Controller::check_mobile_client_permission()`.
- Active uniquement si `cgt_cal_settings['mobile_api_require_key'] == 1`.
- Vérifiée par comparaison en temps constant (`hash_equals()`). Si absente, vide ou invalide : HTTP **`403 Forbidden`** (`cgt_cal_invalid_app_key`).
- L'application mobile sait si elle doit l'envoyer en lisant `requires_app_key` dans `GET /manifest`.

### 2.2 Limitation de débit (Rate-Limiting par IP hashée)
Aucune adresse IP en clair n'est stockée. L'empreinte est calculée via `hash_hmac('sha256', $_SERVER['REMOTE_ADDR'], wp_salt('auth'))` et tronquée à 24 caractères :
- **`POST /push/register` et `POST /push/unregister` :** clé transient `cgt_cal_rl_push_<24 hex>` (TTL 10 minutes). Le compteur est incrémenté **à chaque requête** passant `check_mobile_client_permission()`. À partir de 30 requêtes en 10 minutes : HTTP **`429 Too Many Requests`** (`cgt_cal_push_rate_limited`).

### 2.3 Authentification `POST /push/send`
- Protégé par `current_user_can('edit_posts')` : utiliser un **Mot de passe d'application WordPress** (*Application Passwords*) via HTTP Basic Auth sur **HTTPS** (`Authorization: Basic <base64(user:app_password)>`), ou un cookie + `X-WP-Nonce` en session admin.
- Sans authentification : HTTP **`401 Unauthorized`** (`rest_forbidden`). Sans capacité `edit_posts` : HTTP **`403 Forbidden`** (`rest_forbidden`).

---

## 3. SPÉCIFICATION DÉTAILLÉE DES ENDPOINTS

### 3.1 `GET /manifest`

Retourne l'état global de l'agenda, le marqueur de cache `events_generation`, les types d'évènements et l'état des transporteurs Push.

**Requête :**
```http
GET /wp-json/cgt-calendar/v1/manifest HTTP/1.1
Host: cgt-fha.fr
```

**Réponse `200 OK` :**
```json
{
  "plugin_version": "1.1.0",
  "site_name": "Union Locale CGT Foix Haute-Ariège",
  "timezone": "Europe/Paris",
  "server_utc": "2026-11-19T22:15:00Z",
  "events_generation": "1795126500.1245",
  "calendar_page_url": "https://cgt-fha.fr/calendrier/",
  "ics_feed_url": "https://cgt-fha.fr/?cgt_ics=feed",
  "push_enabled": true,
  "push_providers": ["fcm", "webhook"],
  "requires_app_key": false,
  "types": [
    {
      "id": 12,
      "slug": "greve-manifestation",
      "name": "Grève / Manifestation",
      "color": "#d20012",
      "upcoming_count": 2
    }
  ]
}
```
> Si `enable_ics_feed` est désactivé dans les réglages, `ics_feed_url` vaut `""`.

---

### 3.2 `GET /events`

Retourne un tableau JSON d'objets `EventDto` paginé, accompagné des en-têtes WordPress `X-WP-Total` et `X-WP-TotalPages`.

**Paramètres Query :**

| Paramètre | Type | Défaut | Contraintes / Valeurs | Description |
| :--- | :--- | :--- | :--- | :--- |
| `page` | `integer` | `1` | `>= 1` | Numéro de page. |
| `per_page` | `integer` | `20` | `1` à `100` | Taille de page. |
| `from` | `string` | `""` | ISO-8601 ou `YYYY-MM-DD` | Borne min sur `end_utc` (`YYYY-MM-DD` → `00:00:00` local). |
| `to` | `string` | `""` | ISO-8601 ou `YYYY-MM-DD` | Borne max sur `start_utc` (`YYYY-MM-DD` → `23:59:59` local). |
| `include_past` | `boolean` | `false` | `true` \| `false` | Inclut les évènements dont `end_utc < now` (ignoré si `from` est fourni). |
| `type` | `string` | `""` | slug `cgt_event_type` | Filtre par type d'évènement (`sanitize_title`). |
| `audience` | `string` | `""` | `""`, `"public"`, `"syndique"` | Filtre par badge public. |
| `status` | `string` | `""` | `""`, `"scheduled"`, `"postponed"`, `"cancelled"` | Filtre par statut d'évènement. |
| `search` | `string` | `""` | chaîne libre | Recherche SQL `LIKE` dans `post_title`, `post_content`, `post_excerpt`. |
| `order` | `string` | `"asc"` | `"asc"` \| `"desc"` | Tri sur `start_utc`, puis `post_id`. |

**Requête :**
```http
GET /wp-json/cgt-calendar/v1/events?include_past=false&per_page=20&page=1 HTTP/1.1
Host: cgt-fha.fr
```

**Réponse `200 OK` :**
```http
HTTP/1.1 200 OK
Content-Type: application/json; charset=UTF-8
X-WP-Total: 4
X-WP-TotalPages: 1
```
```json
[
  {
    "id": 145,
    "slug": "greve-interprofessionnelle-foix",
    "url": "https://cgt-fha.fr/evenement/greve-interprofessionnelle-foix/",
    "ics_url": "https://cgt-fha.fr/?cgt_ics=event&id=145",
    "title": "Grève et manifestation interprofessionnelle",
    "excerpt": "Rassemblement dès 10h30 aux Allées de Villote à Foix…",
    "description_html": "<p>Rassemblement unitaire...</p>",
    "description_plain": "Rassemblement unitaire...",
    "start_local": "2026-11-26 10:30:00",
    "end_local": "2026-11-26 13:00:00",
    "start_iso": "2026-11-26T10:30:00+01:00",
    "end_iso": "2026-11-26T13:00:00+01:00",
    "start_utc": "2026-11-26T09:30:00Z",
    "end_utc": "2026-11-26T12:00:00Z",
    "timezone": "Europe/Paris",
    "is_all_day": false,
    "formatted_date_box": {
      "day_number": "26",
      "month_short": "NOV.",
      "weekday": "Jeudi",
      "date_label": "Jeudi 26 novembre 2026",
      "card_date": "26 novembre",
      "time_label": "10h30 – 13h00",
      "compact_label": "26 novembre • 10h30 – 13h00"
    },
    "status": { "code": "scheduled", "label": "Maintenu" },
    "audience": { "code": "public", "label": "Public" },
    "types": [
      { "id": 12, "slug": "greve-manifestation", "name": "Grève / Manifestation", "color": "#d20012" }
    ],
    "cover_image": {
      "url": "",
      "has_image": false,
      "fallback_color": "#d20012"
    },
    "location": {
      "name": "Allées de Villote",
      "address": "Allées de Villote, 09000 Foix",
      "map_url": "https://www.openstreetmap.org/search?query=Allees+de+Villote+Foix"
    },
    "attachment": null,
    "registration": {
      "enabled": true,
      "source": "cgt-wp-sondages",
      "mode": "external",
      "external_url": "https://cgt-fha.fr/repondre/bus-manif-foix/",
      "registration_url": "https://cgt-fha.fr/repondre/bus-manif-foix/",
      "label": "S'inscrire",
      "max_seats": 55,
      "registered_count": 41,
      "remaining_seats": 14,
      "allow_waitlist": true,
      "is_open": true,
      "deadline_local": "2026-11-25 18:00:00",
      "deadline_utc": "2026-11-25T17:00:00Z"
    },
    "recurrence": {
      "is_recurring": false,
      "freq": "none",
      "interval": 1,
      "until": "",
      "count": 0,
      "exdates": [],
      "origin_year": 2026,
      "occurrence_date": "2026-11-26",
      "occurrence_id": "145-20261126",
      "has_dynamic_tags": false
    },
    "updated_utc": "2026-11-19T21:40:00Z"
  }
]
```

**Réponse `400 Bad Request` (ex. `per_page=500` ou `audience=autre`) :**
```json
{
  "code": "rest_invalid_param",
  "message": "Paramètre(s) non valide(s) : per_page",
  "data": {
    "status": 400,
    "params": {
      "per_page": "per_page doit être compris entre 1 et 100."
    }
  }
}
```

---

### 3.3 `GET /events/sync`

Enveloppe de synchronisation différentielle (*delta sync*) incluant les évènements passés, modifiés ou ajoutés depuis `since`, et la liste des IDs supprimés/dépubliés conservés sur 90 jours (`cgt_cal_deleted_events`).

**Paramètre Query :**
- `since` *(string, défaut `""`)* : horodatage ISO-8601 UTC de dernière synchronisation (ex. `2026-11-18T14:00:00Z`). Si vide, retourne jusqu'à 100 évènements et `deleted_ids: []`.

**Requête :**
```http
GET /wp-json/cgt-calendar/v1/events/sync?since=2026-11-18T14:00:00Z HTTP/1.1
Host: cgt-fha.fr
```

**Réponse `200 OK` :**
```json
{
  "server_utc": "2026-11-19T22:15:00Z",
  "events_generation": "1795126500.1245",
  "updated": [ /* Liste d'objets EventDto */ ],
  "deleted_ids": [98, 102]
}
```

---

### 3.4 `GET /events/{id}`

Retourne un `EventDto` unique ainsi que les liens REST `_links.self` et `_links.alternate`.

**Paramètres :** `id` *(integer >= 1)*, `occurrence` *(string optionnel `YYYY-MM-DD`, alias rétrocompatible `occ`, pour résoudre une occurrence précise d'un évènement récurrent)*.

**Réponse `200 OK` :** objet `EventDto` identique aux éléments de `GET /events`.

**Réponse `404 Not Found` (absent, corbeille, brouillon ou non `cgt_event`) :**
```json
{
  "code": "cgt_cal_event_not_found",
  "message": "Évènement introuvable.",
  "data": { "status": 404 }
}
```

---

### 3.5 `GET /types`

Retourne la liste des termes `cgt_event_type` triés par `name ASC` avec le nombre d'évènements publiés à venir (`end_utc >= now_utc`).

**Réponse `200 OK` :**
```json
[
  {
    "id": 13,
    "slug": "assemblee-generale",
    "name": "Assemblée Générale",
    "color": "#a8000e",
    "upcoming_count": 1
  },
  {
    "id": 12,
    "slug": "greve-manifestation",
    "name": "Grève / Manifestation",
    "color": "#d20012",
    "upcoming_count": 2
  }
]
```

---

### 3.6 `POST /push/register`

Enregistre ou réactive un jeton Push (`token_hash = sha256(push_token)`) dans `cgt_cal_push_devices`.

**En-tête conditionnel :** `X-CGT-App-Key: <clé>` si `manifest.requires_app_key === true`.

**Corps JSON :**

| Champ | Type | Requis | Contraintes | Défaut |
| :--- | :--- | :--- | :--- | :--- |
| `push_token` | `string` | Oui | `minLength: 16`, `maxLength: 512` | — |
| `provider` | `string` | Non | `"fcm"` \| `"webhook"` | `"fcm"` |
| `platform` | `string` | Non | `"android"` \| `"ios"` \| `"kmp"` | `"android"` |
| `topics` | `string[]` | Non | Slugs `cgt_event_type` ou `["all"]` | `["all"]` |
| `app_version` | `string` | Non | `maxLength: 40` | `""` |

**Réponse `200 OK` :**
```json
{
  "registered": true,
  "device_id": 14,
  "provider": "fcm",
  "platform": "android",
  "topics": ["all", "greve-manifestation"],
  "updated_utc": "2026-11-19T22:16:00Z"
}
```

**Erreurs possibles :**
- `400` (`rest_invalid_param`, `cgt_cal_invalid_push_token`)
- `403` (`cgt_cal_invalid_app_key`)
- `429` (`cgt_cal_push_rate_limited`)

---

### 3.8 `POST /push/unregister`

Passe `active = 0` sur l'enregistrement correspondant à `sha256(push_token)`.

**En-tête conditionnel :** `X-CGT-App-Key: <clé>` si `manifest.requires_app_key === true`.

**Corps JSON :**
```json
{
  "push_token": "fcm_ou_unifiedpush_token_d_au_moins_16_caracteres..."
}
```

**Réponse `200 OK` :**
```json
{
  "unregistered": true,
  "updated_utc": "2026-11-19T22:20:00Z"
}
```

**Erreurs possibles :** `400` (`rest_invalid_param`), `403` (`cgt_cal_invalid_app_key`), `429` (`cgt_cal_push_rate_limited`).

---

### 3.9 `POST /push/send` *(Authentifié `edit_posts`)*

Planifie (`async: true`) ou exécute immédiatement (`async: false`) une notification Push vers tous les terminaux abonnés correspondants.

**Corps JSON :**

| Champ | Type | Requis | Contraintes | Défaut |
| :--- | :--- | :--- | :--- | :--- |
| `event_id` | `integer` | Non | `>= 0` (`0` = annonce libre sans évènement) | `0` |
| `type` | `string` | Non | `"new_event"`, `"reminder"`, `"cancelled"`, `"announcement"` | `"announcement"` |
| `title` | `string` | Requis si `event_id == 0` | `maxLength: 255` | `""` *(généré via template si `event_id > 0`)* |
| `body` | `string` | Requis si `event_id == 0` | `maxLength: 1000` | `""` *(généré via template si `event_id > 0`)* |
| `topics` | `string[]` | Non | Utilisé uniquement si `event_id == 0` | `["all"]` |
| `async` | `boolean` | Non | `true` (WP-Cron +2s) \| `false` (synchrone) | `true` |

**Réponse `202 Accepted` :**
```json
{
  "queued": true,
  "log_id": 19
}
```

**Erreurs possibles :**
- `400` (`cgt_cal_push_empty` si `event_id == 0` avec `title` ou `body` vide)
- `401` / `403` (`rest_forbidden` si non authentifié ou sans capacité `edit_posts`)
- `404` (`cgt_cal_push_invalid_event` si `event_id > 0` inexistant ou non publié)
- `500` (`cgt_cal_push_log_error`)

---

## 4. PROTOCOLE OFFLINE-FIRST & MODÈLES KOTLIN (`cgt-mobile-app`)

### 4.1 Algorithme de synchronisation

1. Au lancement / reprise de l'app : appeler `GET /manifest`.
2. Comparer `manifest.events_generation` avec la valeur stockée en base locale (SQLDelight / Room).
   - Si identique : aucune requête réseau supplémentaire.
   - Si différent :
     - **Premier démarrage** (aucun `last_server_utc`) : appeler `GET /events?include_past=false&per_page=100&page=1` (itérer si `X-WP-TotalPages > 1`) et sauvegarder `manifest.server_utc` + `manifest.events_generation`.
     - **Mises à jour suivantes** : appeler `GET /events/sync?since={last_server_utc}`, upsert `updated`, supprimer `deleted_ids`, puis sauvegarder le nouveau `server_utc` et `events_generation`.

### 4.2 Vérification de la signature Webhook côté serveur KMP / Relais

```kotlin
import java.security.MessageDigest
import javax.crypto.Mac
import javax.crypto.spec.SecretKeySpec

fun verifyCgtWebhookSignature(rawBodyBytes: ByteArray, providedHeader: String?, secret: String): Boolean {
    if (providedHeader.isNullOrBlank()) return false
    val mac = Mac.getInstance("HmacSHA256")
    mac.init(SecretKeySpec(secret.toByteArray(Charsets.UTF_8), "HmacSHA256"))
    val expectedHex = mac.doFinal(rawBodyBytes).joinToString("") { "%02x".format(it) }
    val expected = "sha256=$expectedHex"
    return MessageDigest.isEqual(
        expected.toByteArray(Charsets.UTF_8),
        providedHeader.toByteArray(Charsets.UTF_8)
    )
}
```

### 4.3 Modèles `kotlinx.serialization` (`@Serializable`) prêts à l'emploi

```kotlin
import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable

@Serializable
data class CalendarManifestDto(
    @SerialName("plugin_version") val pluginVersion: String,
    @SerialName("site_name") val siteName: String,
    val timezone: String,
    @SerialName("server_utc") val serverUtc: String,
    @SerialName("events_generation") val eventsGeneration: String,
    @SerialName("calendar_page_url") val calendarPageUrl: String,
    @SerialName("ics_feed_url") val icsFeedUrl: String,
    @SerialName("push_enabled") val pushEnabled: Boolean,
    @SerialName("push_providers") val pushProviders: List<String> = emptyList(),
    @SerialName("requires_app_key") val requiresAppKey: Boolean = false,
    val types: List<EventTypeDto> = emptyList()
)

@Serializable
data class EventDeltaSyncDto(
    @SerialName("server_utc") val serverUtc: String,
    @SerialName("events_generation") val eventsGeneration: String,
    val updated: List<EventDto> = emptyList(),
    @SerialName("deleted_ids") val deletedIds: List<Long> = emptyList()
)

@Serializable
data class EventDto(
    val id: Long,
    val slug: String,
    val url: String,
    @SerialName("ics_url") val icsUrl: String,
    val title: String,
    val excerpt: String,
    @SerialName("description_html") val descriptionHtml: String,
    @SerialName("description_plain") val descriptionPlain: String,
    @SerialName("start_local") val startLocal: String,
    @SerialName("end_local") val endLocal: String,
    @SerialName("start_iso") val startIso: String,
    @SerialName("end_iso") val endIso: String,
    @SerialName("start_utc") val startUtc: String,
    @SerialName("end_utc") val endUtc: String,
    val timezone: String,
    @SerialName("is_all_day") val isAllDay: Boolean,
    @SerialName("formatted_date_box") val formattedDateBox: EventDateBoxDto,
    val status: CodeLabelDto,
    val audience: CodeLabelDto,
    val types: List<EventTypeDto> = emptyList(),
    @SerialName("cover_image") val coverImage: EventCoverImageDto,
    val location: EventLocationDto,
    val attachment: EventAttachmentDto? = null,
    val registration: EventRegistrationDto? = null,
    val recurrence: EventRecurrenceDto? = null,
    @SerialName("updated_utc") val updatedUtc: String
)

@Serializable
data class EventDateBoxDto(
    @SerialName("day_number") val dayNumber: String,
    @SerialName("month_short") val monthShort: String,
    val weekday: String,
    @SerialName("date_label") val dateLabel: String,
    @SerialName("card_date") val cardDate: String,
    @SerialName("time_label") val timeLabel: String,
    @SerialName("compact_label") val compactLabel: String
)

@Serializable
data class CodeLabelDto(val code: String, val label: String)

@Serializable
data class EventTypeDto(
    val id: Long,
    val slug: String,
    val name: String,
    val color: String,
    @SerialName("upcoming_count") val upcomingCount: Int = 0
)

@Serializable
data class EventCoverImageDto(
    val url: String = "",
    @SerialName("has_image") val hasImage: Boolean = false,
    @SerialName("fallback_color") val fallbackColor: String = "#d20012"
)

@Serializable
data class EventLocationDto(
    val name: String = "",
    val address: String = "",
    @SerialName("map_url") val mapUrl: String = ""
)

@Serializable
data class EventAttachmentDto(
    val type: String,
    val url: String,
    val label: String,
    val filename: String = "",
    @SerialName("mime_type") val mimeType: String = "",
    @SerialName("size_bytes") val sizeBytes: Long = 0,
    @SerialName("size_human") val sizeHuman: String = ""
)

@Serializable
data class EventRegistrationDto(
    val enabled: Boolean,
    val source: String = "external",
    val mode: String = "external",
    val label: String,
    @SerialName("external_url") val externalUrl: String = "",
    @SerialName("registration_url") val registrationUrl: String = "",
    @SerialName("max_seats") val maxSeats: Int = 0,
    @SerialName("registered_count") val registeredCount: Int = 0,
    @SerialName("remaining_seats") val remainingSeats: Int? = null,
    @SerialName("allow_waitlist") val allowWaitlist: Boolean = false,
    @SerialName("is_open") val isOpen: Boolean = true,
    @SerialName("deadline_local") val deadlineLocal: String = "",
    @SerialName("deadline_utc") val deadlineUtc: String = "",
    @SerialName("campaign_id") val campaignId: Long? = null,
    @SerialName("campaign_slug") val campaignSlug: String? = null,
    @SerialName("campaign_title") val campaignTitle: String? = null,
    @SerialName("campaign_mode") val campaignMode: String? = null
)

@Serializable
data class EventRecurrenceDto(
    @SerialName("is_recurring") val isRecurring: Boolean = false,
    val freq: String = "none",
    val interval: Int = 1,
    val until: String = "",
    val count: Int = 0,
    val exdates: List<String> = emptyList(),
    @SerialName("origin_year") val originYear: Int = 0,
    @SerialName("occurrence_date") val occurrenceDate: String = "",
    @SerialName("occurrence_id") val occurrenceId: String = "",
    @SerialName("has_dynamic_tags") val hasDynamicTags: Boolean = false
)

@Serializable
data class PushRegisterRequest(
    @SerialName("push_token") val pushToken: String,
    val provider: String = "fcm",
    val platform: String = "android",
    val topics: List<String> = listOf("all"),
    @SerialName("app_version") val appVersion: String = ""
)

@Serializable
data class PushRegisterResponse(
    val registered: Boolean,
    @SerialName("device_id") val deviceId: Long,
    val provider: String,
    val platform: String,
    val topics: List<String> = emptyList(),
    @SerialName("updated_utc") val updatedUtc: String
)

@Serializable
data class PushUnregisterRequest(
    @SerialName("push_token") val pushToken: String
)

@Serializable
data class PushUnregisterResponse(
    val unregistered: Boolean,
    @SerialName("updated_utc") val updatedUtc: String
)

@Serializable
data class WpRestErrorDto(
    val code: String,
    val message: String,
    val data: WpRestErrorDataDto? = null
)

@Serializable
data class WpRestErrorDataDto(
    val status: Int = 400
)
```
