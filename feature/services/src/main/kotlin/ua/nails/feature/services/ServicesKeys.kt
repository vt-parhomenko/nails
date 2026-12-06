package ua.nails.feature.services

import androidx.navigation3.runtime.EntryProviderScope
import androidx.navigation3.runtime.NavKey
import kotlinx.serialization.Serializable
import ua.nails.core.ui.navigation.ServicesKey

// Screens of the services feature (architecture 10.4). The list «Послуги», which «Ще» opens, is `ServicesKey` in
// `:core:ui`.

/** A new service ([serviceId] null: first the catalog or «Своя послуга») or the edit of one. */
@Serializable
data class ServiceFormKey(val serviceId: String? = null) : NavKey

/** Screens of the services feature for the app's entry provider (architecture 10.3, 10.4). */
fun EntryProviderScope<NavKey>.servicesEntries() {
    entry<ServicesKey> { ServicesRoute() }
    entry<ServiceFormKey> { key -> ServiceFormRoute(key) }
}
