package ua.nails.core.ui.navigation

import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.ModalBottomSheet
import androidx.compose.runtime.Composable
import androidx.compose.ui.window.DialogProperties
import androidx.navigation3.runtime.NavEntry
import androidx.navigation3.scene.DialogSceneStrategy
import androidx.navigation3.scene.OverlayScene
import androidx.navigation3.scene.Scene
import androidx.navigation3.scene.SceneStrategy
import androidx.navigation3.scene.SceneStrategyScope
import androidx.navigation3.scene.SinglePaneSceneStrategy

/**
 * How a screen is shown over the stack, as `metadata` of its entry (`entry<Key>(metadata = …)`). Without it a screen
 * takes the whole content area. `:app` gives NavDisplay [appSceneStrategies], which understand these.
 */
object SceneMetadata {
    /** A standard Material 3 `ModalBottomSheet` over the screens under it (architecture 1.5, 10.10). */
    fun bottomSheet(): Map<String, Any> = mapOf(BOTTOM_SHEET to true)

    /**
     * A dialog over everything, the bottom bar included, filling the window (the QR code for a client to scan,
     * architecture 10.10). The content draws behind the system bars and pads itself.
     */
    fun fullScreenDialog(): Map<String, Any> =
        DialogSceneStrategy.dialog(DialogProperties(usePlatformDefaultWidth = false, decorFitsSystemWindows = false))

    internal const val BOTTOM_SHEET = "ua.nails.scene.bottomSheet"
}

/** Bottom sheets, then dialogs, then a single screen: the scene strategies of the app's NavDisplay, in order. */
fun <T : Any> appSceneStrategies(): List<SceneStrategy<T>> =
    listOf(BottomSheetSceneStrategy(), DialogSceneStrategy(), SinglePaneSceneStrategy())

/** The top entry marked [SceneMetadata.bottomSheet] in a `ModalBottomSheet`; a swipe down or "back" pops it. */
internal class BottomSheetSceneStrategy<T : Any> : SceneStrategy<T> {
    override fun SceneStrategyScope<T>.calculateScene(entries: List<NavEntry<T>>): Scene<T>? {
        val last = entries.lastOrNull() ?: return null
        if (last.metadata[SceneMetadata.BOTTOM_SHEET] != true) return null
        val below = entries.dropLast(1)
        return BottomSheetScene(key = last.contentKey, entry = last, previousEntries = below, overlaidEntries = below, onBack = onBack)
    }
}

@OptIn(ExperimentalMaterial3Api::class)
private data class BottomSheetScene<T : Any>(
    override val key: Any,
    private val entry: NavEntry<T>,
    override val previousEntries: List<NavEntry<T>>,
    override val overlaidEntries: List<NavEntry<T>>,
    private val onBack: () -> Unit,
) : OverlayScene<T> {
    override val entries: List<NavEntry<T>> = listOf(entry)

    override val content: @Composable () -> Unit = {
        ModalBottomSheet(onDismissRequest = onBack) { entry.Content() }
    }
}
