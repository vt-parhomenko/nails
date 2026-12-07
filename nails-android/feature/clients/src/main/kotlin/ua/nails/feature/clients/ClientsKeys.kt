package ua.nails.feature.clients

import androidx.navigation3.runtime.NavKey
import kotlinx.serialization.Serializable

// Screens of the clients feature (architecture 10.4). The card, which other features open too, is `ClientKey` in
// `:core:ui` (`ua.nails.core.ui.navigation`).

/** «Клієнти»: the root of the tab — list, search, the blacklist filter. */
@Serializable
data object ClientsKey : NavKey

/** A new client ([clientId] null, [name] prefilled from the search) or the edit of a card. */
@Serializable
data class ClientFormKey(val clientId: String? = null, val name: String? = null) : NavKey

/** «Об'єднати»: pick another client whose appointments and contacts move into [clientId] (owner only). */
@Serializable
data class ClientMergeKey(val clientId: String) : NavKey
