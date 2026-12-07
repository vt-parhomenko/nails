package ua.nails.core.ui.navigation

import androidx.compose.runtime.staticCompositionLocalOf
import androidx.navigation3.runtime.NavKey

/**
 * Navigation for screens (architecture 10.3). `:app` owns a back stack per bottom bar tab and implements this.
 *
 * Keys are `@Serializable` data classes/objects implementing [NavKey], declared in the feature that shows them.
 * A feature registers its screens with an `EntryProviderScope<NavKey>.xxxEntries()` function that `:app` calls.
 * Features never depend on each other: a key another feature must open goes to `:core:ui` (`navigation` package).
 */
interface Navigator {
    /** Opens [key] on top of the current tab's stack. */
    fun navigate(key: NavKey)

    /** Closes the top screen; at the root of a tab returns to the start tab. False when there is nothing to close. */
    fun goBack(): Boolean
}

val LocalNavigator = staticCompositionLocalOf<Navigator> { error("Navigator is provided by :app") }
