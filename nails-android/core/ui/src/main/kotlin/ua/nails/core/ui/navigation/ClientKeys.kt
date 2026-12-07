package ua.nails.core.ui.navigation

import androidx.navigation3.runtime.NavKey
import kotlinx.serialization.Serializable

// Screens of :feature:clients that other features open too (architecture 10.3): the client card from the
// appointment details; later from a conversation (stage 2) and from the agent's cards (milestone 1.6).

/** Client card (architecture 10.4): contacts, notes, blacklist, merges, history, «Записати». */
@Serializable
data class ClientKey(val id: String) : NavKey
