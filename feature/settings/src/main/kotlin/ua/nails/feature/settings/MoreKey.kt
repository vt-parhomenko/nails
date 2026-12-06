package ua.nails.feature.settings

import androidx.navigation3.runtime.EntryProviderScope
import androidx.navigation3.runtime.NavKey
import kotlinx.serialization.Serializable
import ua.nails.core.ui.navigation.SceneMetadata
import ua.nails.core.ui.navigation.ShareKey

/** Root of the "Ще" tab (architecture 10.3). */
@Serializable
data object MoreKey : NavKey

/** «Налаштування»: appearance now (plan 1.4.12); profile, notifications and voice come in plan 1.4.5. */
@Serializable
data object SettingsKey : NavKey

/** The QR code of «Поділитись» over the whole screen (architecture 10.10), opened from the sheet. */
@Serializable
data object ShareQrKey : NavKey

/**
 * Screens of the settings feature for the app's entry provider: «Ще», «Налаштування» (1.4.12), «Поділитись» and its
 * QR code (1.4.10). Plan 1.4.5 adds «Профіль», «Лендінг», «Статистика» and the rest of the settings. «Послуги»,
 * «Графік роботи» and «Правила запису» (1.4.4) live in their own features and open from «Ще» through keys in
 * `:core:ui`.
 */
fun EntryProviderScope<NavKey>.settingsEntries() {
    entry<MoreKey> { MoreRoute() }
    entry<SettingsKey> { SettingsRoute() }
    // «Сьогодні» opens the sheet by ShareKey from :core:ui; its QR code covers the whole screen, bottom bar included.
    entry<ShareKey>(metadata = SceneMetadata.bottomSheet()) { ShareRoute() }
    entry<ShareQrKey>(metadata = SceneMetadata.fullScreenDialog()) { ShareQrRoute() }
}
