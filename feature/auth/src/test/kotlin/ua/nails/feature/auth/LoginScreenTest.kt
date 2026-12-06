package ua.nails.feature.auth

import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.junit4.v2.createComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performTextInput
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import ua.nails.core.designsystem.theme.NailsTheme

/** Robolectric (SDK 36, see robolectric.properties) Compose test of the stateless screen. */
@RunWith(RobolectricTestRunner::class)
class LoginScreenTest {
    @get:Rule
    val compose = createComposeRule()

    @Test
    fun showsErrorsAndForwardsInput() {
        var phone = ""
        var submits = 0
        compose.setContent {
            NailsTheme {
                LoginScreen(
                    state = LoginUiState(phoneInvalid = true, error = LoginError.TooManyAttempts),
                    onPhoneChange = { phone = it },
                    onCodeChange = {},
                    onSubmit = { submits++ },
                )
            }
        }

        compose.onNodeWithText("Вхід").assertExists()
        compose.onNodeWithText("Введіть 9 цифр номера після +380").assertExists()
        compose.onNodeWithText("Забагато спроб. Зачекайте кілька хвилин і спробуйте знову.").assertExists()
        compose.onNodeWithTag(TAG_PHONE).performTextInput("671234567")
        compose.onNodeWithTag(TAG_SUBMIT).performClick()

        assertEquals("671234567", phone)
        assertEquals(1, submits)
    }

    @Test
    fun rejectedCodeKeepsTheHintInsteadOfTheLengthError() {
        // On a device the wrong 6-digit code showed "Код має містити 6 цифр" under the field.
        compose.setContent {
            NailsTheme {
                LoginScreen(
                    state = LoginUiState(
                        phoneDigits = "501234567",
                        code = "000000",
                        codeRejected = true,
                        error = LoginError.InvalidCredentials,
                    ),
                    onPhoneChange = {},
                    onCodeChange = {},
                    onSubmit = {},
                )
            }
        }

        compose.onNodeWithText("Неправильний номер або код. Перевірте й спробуйте ще раз.").assertExists()
        compose.onNodeWithText("6 цифр із SMS або від оператора").assertExists()
        compose.onNodeWithText("Код має містити 6 цифр").assertDoesNotExist()
    }

    @Test
    fun formIsDisabledWhileSubmitting() {
        compose.setContent {
            NailsTheme {
                LoginScreen(
                    state = LoginUiState(phoneDigits = "671234567", code = "123456", isSubmitting = true),
                    onPhoneChange = {},
                    onCodeChange = {},
                    onSubmit = {},
                )
            }
        }

        compose.onNodeWithTag(TAG_SUBMIT).assertIsNotEnabled()
        compose.onNodeWithTag(TAG_PHONE).assertIsNotEnabled()
    }
}
