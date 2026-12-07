package ua.nails.feature.clients

import androidx.navigation3.runtime.EntryProviderScope
import androidx.navigation3.runtime.NavKey
import ua.nails.core.ui.navigation.ClientKey

/** Screens of the clients feature for the app's entry provider (architecture 10.3, 10.4). */
fun EntryProviderScope<NavKey>.clientsEntries() {
    entry<ClientsKey> { ClientsRoute() }
    entry<ClientKey> { key -> ClientRoute(clientId = key.id) }
    entry<ClientFormKey> { key -> ClientFormRoute(key) }
    entry<ClientMergeKey> { key -> ClientMergeRoute(clientId = key.clientId) }
}
