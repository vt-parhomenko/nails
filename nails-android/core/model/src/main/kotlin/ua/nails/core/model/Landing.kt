package ua.nails.core.model

import java.time.OffsetDateTime

/** How the address is shown to clients (architecture 4.2, 11.7): the street, or only the city. */
enum class AddressPrecision(val apiValue: String) {
    Exact("exact"),

    /** Only the city and «Точну адресу майстер повідомить після запису». */
    District("district"),
    ;

    companion object {
        fun fromApi(value: String?): AddressPrecision = if (value == District.apiValue) District else Exact
    }
}

/** Public contacts of the tenant (architecture 7.15); null — not filled. */
data class TenantContacts(
    /** E.164. */
    val phonePublic: String? = null,
    val instagramUsername: String? = null,
    /** `viber://…` or `https://…`. */
    val viberUrl: String? = null,
)

/**
 * GET /tenant (architecture 7.15): the same data the landing, the booking page and «Поділитись» show. [version] goes to
 * `If-Match` of PATCH /tenant.
 */
data class TenantProfile(
    val id: String,
    val slug: String,
    val name: String,
    val mode: TenantMode,
    val city: String?,
    val address: String?,
    val addressPrecision: AddressPrecision,
    val lat: Double?,
    val lng: Double?,
    val contacts: TenantContacts,
    val version: Long,
)

/**
 * PATCH /tenant: only the given fields change. A [Patch] of null clears an optional field (a contact is removed);
 * a null property is not sent at all. [mode] — «Режим роботи» in «Налаштування» (solo can't be chosen while more than one
 * master is active: 422 `errors.mode`).
 */
data class TenantProfileChanges(
    val name: String? = null,
    val slug: String? = null,
    val city: Patch<String?>? = null,
    val address: Patch<String?>? = null,
    val addressPrecision: AddressPrecision? = null,
    val phonePublic: Patch<String?>? = null,
    val instagramUsername: Patch<String?>? = null,
    val viberUrl: Patch<String?>? = null,
    val mode: TenantMode? = null,
) {
    val isEmpty: Boolean
        get() = name == null && slug == null && city == null && address == null && addressPrecision == null &&
            phonePublic == null && instagramUsername == null && viberUrl == null && mode == null
}

/** Contacts of the landing (architecture 11.7): the landing controls only their order and visibility. */
enum class LandingContactKind(val apiValue: String) {
    Phone("phone"),
    Address("address"),
    Instagram("instagram"),

    /** The master's bot; appears by itself once connected (stage 2). */
    Telegram("telegram"),
    Viber("viber"),
    ;

    companion object {
        /** Null for a kind this build does not know: it is kept as the server sent it. */
        fun fromApi(value: String?): LandingContactKind? = entries.firstOrNull { it.apiValue == value }
    }
}

/** [filled] — whether the profile has a value: an unfilled contact is not shown on the page whatever [visible] says. */
data class LandingContact(val kind: LandingContactKind, val visible: Boolean, val filled: Boolean = true)

/** A service for online booking on the landing, in the order of the page. */
data class LandingService(val serviceId: String, val name: String, val visible: Boolean)

/** Blocks of the landing that can be hidden (architecture 11.7). */
enum class LandingBlock(val apiValue: String) {
    About("about"),
    Services("services"),
    Portfolio("portfolio"),
    Contacts("contacts"),
}

/** One of the accent presets (`#rrggbb`), all dark enough for white text on the page. */
data class AccentPreset(val key: String, val color: String)

enum class PhotoStatus {
    /** Variants are still being made: re-read in a few seconds. */
    Processing,
    Ready,

    /** The file could not be read: delete it and add another one. */
    Failed,
    ;

    companion object {
        fun fromApi(value: String?): PhotoStatus = when (value) {
            "ready" -> Ready
            "failed" -> Failed
            else -> Processing
        }
    }
}

/** A cover or an avatar of the landing; [url] (up to 1080 px) and [thumbnailUrl] (320 px) are null until ready. */
data class LandingPhoto(
    val status: PhotoStatus,
    val width: Int?,
    val height: Int?,
    val url: String?,
    val thumbnailUrl: String?,
)

enum class LandingPhotoSlot(val apiValue: String) {
    /** The cover; the server also makes the 1200×630 picture for social networks from it. */
    Hero("hero"),
    Avatar("avatar"),
}

/**
 * The editable part of the landing draft: PUT /tenant/landing replaces all of it at once (architecture 7.23).
 * [accentColor] is a preset key or `#rrggbb`; texts may be null.
 */
data class LandingDraft(
    val accentColor: String,
    val headline: String?,
    val about: String?,
    val contacts: List<LandingContact>,
    val services: List<LandingService>,
    val blocks: Map<LandingBlock, Boolean>,
    val indexable: Boolean,
) {
    fun isShown(block: LandingBlock): Boolean = blocks[block] ?: true
}

/** GET /tenant/landing: the draft, the photos and the state of publication. The page changes only on publishing. */
data class Landing(
    /** `example.ua/{slug}`. */
    val url: String,
    val draft: LandingDraft,
    val accentPresets: List<AccentPreset>,
    val hero: LandingPhoto?,
    val avatar: LandingPhoto?,
    /** Null — never published: the page shows the default look and is not indexed. */
    val publishedAt: OffsetDateTime?,
    val hasUnpublishedChanges: Boolean,
    val version: Long,
) {
    fun photo(slot: LandingPhotoSlot): LandingPhoto? = when (slot) {
        LandingPhotoSlot.Hero -> hero
        LandingPhotoSlot.Avatar -> avatar
    }
}

/** A photo of the portfolio (architecture 7.23); at most [PortfolioItem.MAX_ITEMS]. */
data class PortfolioItem(
    val id: String,
    val status: PhotoStatus,
    val width: Int?,
    val height: Int?,
    val url: String?,
    val thumbnailUrl: String?,
    val caption: String?,
    val staffId: String?,
    val serviceId: String?,
    val position: Int,
    val version: Long,
) {
    companion object {
        /** Server limit of the portfolio. */
        const val MAX_ITEMS = 30

        /** Server limit of a caption: one line. */
        const val CAPTION_MAX_LENGTH = 200
    }
}

/** A photo ready to upload: JPEG, PNG or WebP the server accepts (up to 8 MB, 320–6000 px on each side). */
class PhotoUpload(val bytes: ByteArray, val mimeType: String, val fileName: String)
