# Spécification API REST & Notifications Push — Application Mobile Android / KMP

Document de référence technique destiné aux développeurs et agents IA chargés de concevoir l'application mobile **Union Locale CGT Foix Haute-Ariège** (Android / Kotlin Multiplatform).

**Base URL (production) :** `https://cgt-fha.fr/wp-json/cgt-calendar/v1`
*(En cas de permaliens WordPress désactivés : `https://cgt-fha.fr/?rest_route=/cgt-calendar/v1/...`)*

---

## 1. Flux de synchronisation recommandé (Offline-First)

L'application mobile doit pouvoir consulter l'agenda hors-ligne et ne télécharger les données que lorsqu'un évènement a été ajouté, modifié ou supprimé :

1. **Au lancement / reprise de l'application :** appeler `GET /manifest` (réponse JSON légère < 1 Ko).
2. **Comparer `events_generation`** (chaîne microtime stockée localement en base SQLDelight / Room) :
   - Si identique : aucune mise à jour à télécharger.
   - Si différent :
     - **Première synchronisation :** appeler `GET /events?include_past=false&per_page=100&page=1` et mémoriser `server_utc` + `events_generation`.
     - **Synchronisations suivantes (delta sync) :** appeler `GET /events/sync?since={last_server_utc}` pour récupérer uniquement `updated` (ajouts/modifications) et `deleted_ids` (suppressions ou dépublications), puis mettre à jour la base locale.

---

## 2. Catalogue complet des endpoints REST

### 2.1 `GET /manifest` (Public)
Retourne l'état global de l'agenda, les types disponibles et la configuration Push.

**Réponse `200 OK` :**
```json
{
  "plugin_version": "1.0.0",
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

---

### 2.2 `GET /events` (Public, paginé)
Retourne un tableau JSON d'évènements normalisés et les en-têtes standard WordPress `X-WP-Total` et `X-WP-TotalPages`.

**Paramètres Query :**
| Paramètre | Type | Défaut | Description |
| :--- | :--- | :--- | :--- |
| `page` | integer | `1` | Page courante (`>= 1`). |
| `per_page` | integer | `20` | Nombre d'éléments (`1` à `100`). |
| `from` | string | `""` | Date/heure min (ISO-8601 ou `YYYY-MM-DD`). |
| `to` | string | `""` | Date/heure max (ISO-8601 ou `YYYY-MM-DD`). |
| `include_past` | boolean | `false` | Inclure les évènements déjà terminés. |
| `type` | string | `""` | Slug d'un terme `cgt_event_type`. |
| `audience` | string | `""` | `public` ou `syndique` (badge informatif). |
| `status` | string | `""` | `scheduled`, `postponed` ou `cancelled`. |
| `search` | string | `""` | Recherche texte dans titre et contenu. |
| `order` | string | `asc` | `asc` ou `desc` sur `start_utc`. |

---

### 2.3 `GET /events/sync` (Public — Delta Sync)
Retourne l'enveloppe de synchronisation différentielle pour la base locale de l'application.

**Paramètre Query :**
- `since` *(string, ISO-8601 UTC)* : ex. `2026-11-18T14:00:00Z`.

**Réponse `200 OK` :**
```json
{
  "server_utc": "2026-11-19T22:15:00Z",
  "events_generation": "1795126500.1245",
  "updated": [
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
      "attachment": {
        "type": "file",
        "url": "https://cgt-fha.fr/wp-content/uploads/2026/11/tract-26-nov.pdf",
        "label": "Télécharger le tract d'appel (PDF)",
        "filename": "tract-26-nov.pdf",
        "mime_type": "application/pdf",
        "size_bytes": 245120,
        "size_human": "239 Ko"
      },
      "registration": {
        "enabled": true,
        "mode": "internal",
        "label": "Réserver une place au départ du bus",
        "external_url": "",
        "max_seats": 50,
        "registered_count": 14,
        "remaining_seats": 36,
        "is_open": true,
        "deadline_local": "2026-11-25 18:00:00",
        "deadline_utc": "2026-11-25T17:00:00Z"
      },
      "updated_utc": "2026-11-19T21:40:00Z"
    }
  ],
  "deleted_ids": [98, 102]
}
```
> **Note :** `attachment` et `registration` valent `null` lorsqu'ils ne sont pas activés sur l'évènement.

---

### 2.4 `GET /events/{id}` & `GET /types` (Public)
- `GET /events/{id}` retourne un objet `EventDto` unique (`404 cgt_cal_event_not_found` si absent ou non publié).
- `GET /types` retourne la liste des `EventTypeDto` avec `upcoming_count`.

---

### 2.5 `POST /events/{id}/register` (Inscription mobile)
Permet à un·e syndiqué·e ou salarié·e de s'inscrire directement depuis l'écran de détail d'un évènement lorsque `registration.enabled == true && registration.mode == "internal"`.

**Corps JSON :**
```json
{
  "full_name": "Camille Dupont",
  "email": "camille.dupont@exemple.fr",
  "phone": "06 00 00 00 00",
  "union_or_company": "UL Foix / Métallurgie",
  "guests_count": 1,
  "notes": "Départ en covoiturage depuis Tarascon"
}
```

**Réponse `201 Created` :**
```json
{
  "registration_id": 27,
  "event_id": 145,
  "message": "Votre inscription est bien enregistrée. Merci !",
  "registered_count": 15,
  "remaining_seats": 35
}
```

**Codes d'erreur possibles :**
- `400` (`cgt_cal_invalid_name`, `cgt_cal_invalid_email`, `cgt_cal_registration_disabled`, `cgt_cal_event_cancelled`)
- `409` (`cgt_cal_duplicate_registration`, `cgt_cal_insufficient_seats`, `cgt_cal_registration_closed`)
- `429` (`cgt_cal_rate_limited`)

---

## 3. Abonnement & Protocole Notifications Push

Lorsque l'utilisateur active les notifications dans les paramètres de l'application mobile (et lors de chaque renouvellement du jeton FCM / UnifiedPush), l'application doit appeler `POST /push/register`. Lorsqu'il les désactive, elle doit appeler `POST /push/unregister`.

*(Si l'option `requires_app_key` est activée côté WordPress, inclure l'en-tête HTTP `X-CGT-App-Key: <clé>` sur les requêtes `/push/register` et `/push/unregister`.)*

### 3.1 `POST /push/register`
**Corps JSON :**
```json
{
  "push_token": "fcm_ou_unifiedpush_token_d_au_moins_16_caracteres...",
  "provider": "fcm",
  "platform": "android",
  "topics": ["all", "greve-manifestation"],
  "app_version": "1.0.0"
}
```
- `provider` : `"fcm"` ou `"webhook"`
- `platform` : `"android"`, `"kmp"` ou `"ios"`
- `topics` : `["all"]` pour tout recevoir, ou liste des slugs `cgt_event_type` choisis par l'utilisateur.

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

### 3.2 `POST /push/unregister`
```json
{
  "push_token": "fcm_ou_unifiedpush_token..."
}
```

### 3.3 `POST /push/send` (Authentifié `edit_posts`)
Permet à un outil militant externe ou un administrateur authentifié (Mot de passe d'application WordPress en HTTPS Basic Auth) de planifier une notification Push :
```json
{
  "event_id": 145,
  "type": "reminder",
  "title": "Rappel : Rassemblement demain 10h30",
  "body": "Allées de Villote à Foix — Venez nombreux·ses !",
  "async": true
}
```

---

## 4. Contrats de Payload Push reçus côté Mobile / Serveur

### 4.1 Charge `data` FCM HTTP v1 (Android / KMP)
Lorsqu'une notification FCM arrive sur l'appareil (en arrière-plan ou au premier plan), `RemoteMessage.data` contient exclusivement des chaînes :
- `event_id` : `"145"` (`"0"` pour une annonce générale)
- `notification_type` : `"new_event"` | `"reminder"` | `"cancelled"` | `"announcement"`
- `slug` : `"greve-interprofessionnelle-foix"`
- `url` : `"https://cgt-fha.fr/evenement/greve-interprofessionnelle-foix/"`
- `start_utc` : `"2026-11-26T09:30:00Z"`
- `audience` : `"public"` | `"syndique"`

Recommandation Android : ouvrir directement l'écran détail de l'évènement `event_id.toLong()` (après synchronisation si absent du cache local) et utiliser le canal de notification `cgt_events`.

### 4.2 Payload Webhook JSON signé HMAC-SHA256
Si un relais souverain (serveur KMP, UnifiedPush, passerelle `ntfy`) est configuré, WordPress envoie un `POST` JSON accompagné de l'en-tête :
- `X-CGT-Event: push_dispatch`
- `X-CGT-Signature: sha256=<hmac_hex_du_corps_brut>`

Vérification côté serveur récepteur :
```kotlin
// Exemple conceptuel HMAC-SHA256 sur le corps JSON brut reçu
val expected = "sha256=" + hmacSha256Hex(rawBodyBytes, webhookSecret)
require(MessageDigest.isEqual(expected.toByteArray(), providedHeader.toByteArray()))
```

---

## 5. Modèles Kotlin Multiplatform (`kotlinx.serialization`) prêts à l'emploi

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
    val mode: String,
    val label: String,
    @SerialName("external_url") val externalUrl: String = "",
    @SerialName("max_seats") val maxSeats: Int = 0,
    @SerialName("registered_count") val registeredCount: Int = 0,
    @SerialName("remaining_seats") val remainingSeats: Int? = null,
    @SerialName("is_open") val isOpen: Boolean = true,
    @SerialName("deadline_local") val deadlineLocal: String = "",
    @SerialName("deadline_utc") val deadlineUtc: String = ""
)

@Serializable
data class EventRegisterRequest(
    @SerialName("full_name") val fullName: String,
    val email: String,
    val phone: String = "",
    @SerialName("union_or_company") val unionOrCompany: String = "",
    @SerialName("guests_count") val guestsCount: Int = 1,
    val notes: String = ""
)

@Serializable
data class PushRegisterRequest(
    @SerialName("push_token") val pushToken: String,
    val provider: String = "fcm",
    val platform: String = "android",
    val topics: List<String> = listOf("all"),
    @SerialName("app_version") val appVersion: String = ""
)
```
