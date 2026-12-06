package ua.nails.feature.settings

import androidx.navigation3.runtime.EntryProviderScope
import androidx.navigation3.runtime.NavKey
import kotlinx.serialization.Serializable

/** Root of the "Ще" tab (architecture 10.3). */
@Serializable
data object MoreKey : NavKey

/**
 * Screens of the settings feature for the app's entry provider. Plan 1.4.5 adds "Профіль", "Лендінг",
 * "Статистика" entry points and "Налаштування"; 1.4.10 — "Поділитись". "Послуги", "Графік роботи" and "Правила
 * запису" (1.4.4) live in their own features and open from "Ще" through keys in `:core:ui`.
 */
fun EntryProviderScope<NavKey>.settingsEntries() {
    entry<MoreKey> { MoreRoute() }
}
