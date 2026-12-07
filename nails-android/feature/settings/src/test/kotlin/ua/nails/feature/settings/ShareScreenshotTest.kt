package ua.nails.feature.settings

import androidx.compose.ui.test.junit4.v2.createComposeRule
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode
import ua.nails.core.testing.TestShare
import ua.nails.core.testing.assertDrawnInEveryScheme

/** Screenshot test of plans 1.4.10 and 1.4.12: the content of the «Поділитись» sheet in every scheme and mode. */
@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(qualifiers = SCREENSHOT_QUALIFIERS)
class ShareScreenshotTest {
    @get:Rule
    val compose = createComposeRule()

    @Test
    fun shareSheet() = compose.assertDrawnInEveryScheme(name = "share", accent = { primary }) {
        androidx.compose.material3.Surface { ShareSheet(state = ShareUiState(share = TestShare.full)) }
    }
}
