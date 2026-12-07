package ua.nails.core.model

/**
 * Links for «Поділитись» (GET /tenant/share, architecture 7.4, 10.10). The server builds every link, so the app
 * knows neither the domain nor the rules; the `src` label of each booking link (`link`, `qr`, `ig`) goes to the
 * appointment's `referral_src` and the source statistics.
 */
data class TenantShare(
    /** The booking page for sending as a link (`src=link`). */
    val bookingUrl: String,
    /** The same for the QR code (`src=qr`). */
    val qrUrl: String,
    /** The same for the Instagram bio (`src=ig`). */
    val instagramBioUrl: String,
    val landingUrl: String,
    /** «Онлайн-запис · {назва}», under the QR code. */
    val qrCaption: String,
    /** The master's Telegram bot; null until one is connected (stage 2, plan 2.3.2). */
    val telegram: TelegramShare? = null,
    /** Null when the profile has no Instagram. */
    val instagram: InstagramShare? = null,
    /** Null when the profile has no Viber. */
    val viber: ViberShare? = null,
)

data class TelegramShare(
    /** `https://t.me/<bot>?startapp` (booking opens at once) or `https://t.me/<bot>`. */
    val url: String,
    val username: String,
    val hasMainWebApp: Boolean,
    /** `active` or a problem (`token_invalid`, `webhook_mismatch`…, architecture 10.12). */
    val status: String,
) {
    val hasProblem: Boolean get() = status != STATUS_ACTIVE

    companion object {
        const val STATUS_ACTIVE = "active"
    }
}

data class InstagramShare(val url: String, val username: String)

/** `viber://chat?number=%2B380…` or an `https://` link. */
data class ViberShare(val url: String)
