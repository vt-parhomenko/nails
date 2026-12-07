package ua.nails.feature.stats

import androidx.navigation3.runtime.EntryProviderScope
import androidx.navigation3.runtime.NavKey
import ua.nails.core.ui.navigation.StatsKey

/** Screens of the statistics feature for the app's entry provider (plan 1.4.5); «Ще» opens them by [StatsKey]. */
fun EntryProviderScope<NavKey>.statsEntries() {
    entry<StatsKey> { StatsRoute() }
}
