package ua.nails.feature.settings

import android.net.Uri
import android.view.WindowManager
import androidx.activity.ComponentActivity
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollToNode
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.designsystem.theme.qrColors
import ua.nails.core.model.ColorSchemeName
import ua.nails.core.model.TelegramShare
import ua.nails.core.model.TenantShare
import ua.nails.core.testing.TestShare
import ua.nails.core.ui.error.UserError

/**
 * The «Поділитись» sheet with fake answers (plan 1.4.10): rows appear and hide by `null` in the answer, Telegram
 * included; actions get the right links. And the QR screen keeps the screen bright and on. Robolectric SDK 36.
 */
@RunWith(RobolectricTestRunner::class)
class ShareSheetTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private fun show(state: ShareUiState, actions: ShareActions = ShareActions()) {
        compose.setContent { NailsTheme { ShareSheet(state = state, actions = actions) } }
    }

    private fun scrollTo(tag: String) = compose.onNodeWithTag(TAG_SHARE_SHEET).performScrollToNode(hasTestTag(tag))

    @Test
    fun filledProfileShowsViberAndInstagramAndNoBotBeforeStageTwo() {
        show(ShareUiState(share = TestShare.full))

        compose.onNodeWithText("Надіслати посилання на запис").assertExists()
        compose.onNodeWithText("Показати QR-код").assertExists()
        compose.onNodeWithText("Зберегти QR як картинку").assertExists()
        compose.onNodeWithTag(TAG_SHARE_TELEGRAM).assertDoesNotExist()
        scrollTo(TAG_SHARE_VIBER)
        compose.onNodeWithText("viber://chat?number=%2B380671234567").assertExists()
        scrollTo(TAG_SHARE_INSTAGRAM)
        compose.onNodeWithText("@demo.nails").assertExists()
        compose.onNodeWithTag(TAG_SHARE_ADD_VIBER).assertDoesNotExist()
        compose.onNodeWithTag(TAG_SHARE_ADD_INSTAGRAM).assertDoesNotExist()
    }

    @Test
    fun emptyContactsShowWhereToAddThem() {
        show(ShareUiState(share = TestShare.bare))

        compose.onNodeWithTag(TAG_SHARE_VIBER).assertDoesNotExist()
        compose.onNodeWithTag(TAG_SHARE_INSTAGRAM).assertDoesNotExist()
        compose.onNodeWithTag(TAG_SHARE_TELEGRAM).assertDoesNotExist()
        scrollTo(TAG_SHARE_ADD_VIBER)
        compose.onNodeWithText("Додати Viber у профілі").assertExists()
        scrollTo(TAG_SHARE_ADD_INSTAGRAM)
        compose.onNodeWithText("Додати Instagram у профілі").assertExists()
    }

    @Test
    fun connectedBotAppearsWithoutANewReleaseAndWarnsAboutAProblem() {
        var state by mutableStateOf(
            ShareUiState(share = TestShare.full.copy(telegram = TelegramShare("https://t.me/demo_bot?startapp", "demo_bot", true, "active"))),
        )
        val shared = mutableListOf<String>()
        compose.setContent {
            NailsTheme { ShareSheet(state = state, actions = ShareActions(onShareLink = { shared += it })) }
        }

        scrollTo(TAG_SHARE_TELEGRAM)
        compose.onNodeWithText("@demo_bot").assertExists()
        compose.onNodeWithText("Проблема з ботом").assertDoesNotExist()
        compose.onNodeWithText("Telegram-бот").assertExists()

        state = state.copy(share = state.share!!.copy(telegram = state.share!!.telegram!!.copy(status = "token_invalid")))
        compose.onNodeWithText("Проблема з ботом").assertExists()
    }

    @Test
    fun actionsGetTheirLinks() {
        val sent = mutableListOf<String>()
        val copied = mutableListOf<Pair<String, String>>()
        val opened = mutableListOf<String>()
        var qr = 0
        var saved = 0
        show(
            ShareUiState(share = TestShare.full),
            ShareActions(
                onSend = { sent += it },
                onShowQr = { qr++ },
                onSaveQr = { saved++ },
                onCopy = { label, text -> copied += label to text; false },
                onOpen = { opened += it },
            ),
        )

        compose.onNodeWithTag(TAG_SHARE_SEND).performClick()
        compose.onNodeWithTag(TAG_SHARE_SHOW_QR).performClick()
        compose.onNodeWithTag(TAG_SHARE_SAVE_QR).performClick()
        scrollTo(TAG_SHARE_INSTAGRAM)
        compose.onNodeWithText("Відкрити профіль").performClick()
        compose.onNodeWithText("Копіювати посилання для біо").performClick()

        assertEquals(listOf("Онлайн-запис: https://example.ua/demo/book?src=link"), sent)
        assertEquals(1, qr)
        assertEquals(1, saved)
        assertEquals(listOf("https://instagram.com/demo.nails"), opened)
        assertEquals(listOf("Посилання для біо Instagram" to "https://example.ua/demo/book?src=ig"), copied)
    }

    @Test
    fun nothingLoadedYetOfflineSaysSoAndRetries() {
        var retries = 0
        show(ShareUiState(error = UserError.Network), ShareActions(onRetry = { retries++ }))

        compose.onNodeWithText("Повторити").performClick()
        assertEquals(1, retries)
        compose.onNodeWithTag(TAG_SHARE_SEND).assertDoesNotExist()
    }

    @Test
    fun qrScreenKeepsTheScreenBrightAndOnWhileShown() {
        var shown by mutableStateOf(true)
        val share: TenantShare = TestShare.full
        compose.setContent {
            NailsTheme {
                if (shown) ShareQrScreen(ShareQrUiState(share, qrColors(ColorSchemeName.Violet)))
            }
        }
        val window = compose.activity.window

        compose.onNodeWithText("Онлайн-запис · Демо Манікюр").assertExists()
        compose.onNodeWithText("example.ua/demo/book?src=qr").assertExists()
        assertEquals(WindowManager.LayoutParams.BRIGHTNESS_OVERRIDE_FULL, window.attributes.screenBrightness)
        assertTrue(window.attributes.flags and WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON != 0)

        shown = false
        compose.waitForIdle()
        assertEquals(WindowManager.LayoutParams.BRIGHTNESS_OVERRIDE_NONE, window.attributes.screenBrightness)
        assertTrue(window.attributes.flags and WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON == 0)
    }

    @Test
    fun savedPictureOffersToShareIt() {
        val effects = kotlinx.coroutines.flow.MutableSharedFlow<ShareEffect>(replay = 1)
        val sharedImages = mutableListOf<Uri>()
        compose.setContent {
            NailsTheme {
                ShareSheet(state = ShareUiState(share = TestShare.bare), effects = effects, actions = ShareActions(onShareImage = { sharedImages += it }))
            }
        }
        val uri = Uri.parse("content://media/external/images/media/42")
        effects.tryEmit(ShareEffect.QrSaved(uri))

        compose.onNodeWithText("Збережено в Галерею").assertExists()
        compose.onNodeWithText("Поділитися").performClick()
        assertEquals(listOf(uri), sharedImages)
    }
}
