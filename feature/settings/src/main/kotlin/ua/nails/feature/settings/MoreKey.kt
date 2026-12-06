package ua.nails.feature.settings

import androidx.navigation3.runtime.EntryProviderScope
import androidx.navigation3.runtime.NavKey
import kotlinx.serialization.Serializable
import ua.nails.core.ui.navigation.SceneMetadata
import ua.nails.core.ui.navigation.LandingKey
import ua.nails.core.ui.navigation.ProfileKey
import ua.nails.core.ui.navigation.ShareKey

/** Root of the "Ще" tab (architecture 10.3). */
@Serializable
data object MoreKey : NavKey

/** «Налаштування»: profile, appearance (plan 1.4.12), notifications, voice and credits (plan 1.4.5). */
@Serializable
data object SettingsKey : NavKey

/** The portfolio of the landing (plan 1.4.5), opened from «Лендінг». */
@Serializable
data object PortfolioKey : NavKey

/** «Майстри» of the studio owner (architecture 10.4, 10.8), opened from «Налаштування». */
@Serializable
data object StaffListKey : NavKey

/** «Майстер»: one master of «Майстри». */
@Serializable
data class StaffEditKey(val staffId: String) : NavKey

/** The QR code of «Поділитись» over the whole screen (architecture 10.10), opened from the sheet. */
@Serializable
data object ShareQrKey : NavKey

/**
 * Screens of the settings feature for the app's entry provider: «Ще», «Налаштування» (1.4.12, 1.4.5) with «Майстри» and
 * «Майстер» of the studio owner, «Поділитись» and its QR code (1.4.10), «Профіль», «Лендінг» and its portfolio (1.4.5). «Статистика» (1.4.5), «Послуги», «Графік
 * роботи» and «Правила запису» (1.4.4) live in their own features and open from «Ще» through keys in `:core:ui`.
 */
fun EntryProviderScope<NavKey>.settingsEntries() {
    entry<MoreKey> { MoreRoute() }
    entry<SettingsKey> { SettingsRoute() }
    entry<ProfileKey> { ProfileRoute() }
    entry<LandingKey> { LandingRoute() }
    entry<PortfolioKey> { PortfolioRoute() }
    entry<StaffListKey> { StaffListRoute() }
    entry<StaffEditKey> { key -> StaffEditRoute(key) }
    // «Сьогодні» opens the sheet by ShareKey from :core:ui; its QR code covers the whole screen, bottom bar included.
    entry<ShareKey>(metadata = SceneMetadata.bottomSheet()) { ShareRoute() }
    entry<ShareQrKey>(metadata = SceneMetadata.fullScreenDialog()) { ShareQrRoute() }
}
