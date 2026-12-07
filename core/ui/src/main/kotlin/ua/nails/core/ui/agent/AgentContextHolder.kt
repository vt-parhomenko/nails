package ua.nails.core.ui.agent

import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.SideEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.mutableStateListOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.staticCompositionLocalOf
import ua.nails.core.model.AgentContext

/**
 * What the open screen tells the assistant (architecture 10.3, 8.5.1): its date, appointment, client or master. Screens
 * report it with [ReportAgentContext]; the voice layer (`:feature:agent`) reads [current] when a command starts. Several
 * screens may be composed at once (an animation between them): the one composed last wins, and a screen that leaves
 * takes its context with it.
 */
@Stable
class AgentContextHolder {
    private val entries = mutableStateListOf<Pair<Any, AgentContext>>()

    val current: AgentContext get() = entries.lastOrNull()?.second ?: AgentContext.None

    fun put(owner: Any, context: AgentContext) {
        val index = entries.indexOfFirst { it.first === owner }
        if (index < 0) {
            entries += owner to context
        } else if (entries[index].second != context) {
            entries[index] = owner to context
        }
    }

    fun remove(owner: Any) {
        entries.removeAll { it.first === owner }
    }
}

/** Provided by `:app` over the signed-in screens; a screen outside it (a test) reports to nobody. */
val LocalAgentContext = staticCompositionLocalOf<AgentContextHolder?> { null }

/** The open screen's context for the assistant while this composable is on screen. */
@Composable
fun ReportAgentContext(context: AgentContext) {
    val holder = LocalAgentContext.current ?: return
    val owner = remember { Any() }
    DisposableEffect(holder, owner) { onDispose { holder.remove(owner) } }
    SideEffect { holder.put(owner, context) }
}
