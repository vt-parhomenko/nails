package ua.nails.feature.auth

import androidx.compose.ui.test.junit4.v2.createComposeRule
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode
import ua.nails.core.testing.assertDrawnInEveryScheme

/** Screenshot test of plan 1.4.12: «Вхід» in every color scheme, light and dark (the filled button is primary). */
@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(qualifiers = "w360dp-h640dp-xhdpi")
class LoginScreenshotTest {
    @get:Rule
    val compose = createComposeRule()

    @Test
    fun login() = compose.assertDrawnInEveryScheme(name = "login", accent = { primary }) {
        LoginScreen(
            state = LoginUiState(phoneDigits = "671234567", code = "000000"),
            onPhoneChange = {},
            onCodeChange = {},
            onSubmit = {},
        )
    }
}
