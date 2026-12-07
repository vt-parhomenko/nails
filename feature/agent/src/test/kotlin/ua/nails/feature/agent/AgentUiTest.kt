package ua.nails.feature.agent

import android.os.Looper
import android.os.SystemClock
import androidx.activity.ComponentActivity
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assert
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertTextEquals
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.performTouchInput
import java.io.IOException
import java.time.LocalDate
import java.util.concurrent.TimeUnit
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.Shadows.shadowOf
import ua.nails.core.data.agent.AgentUpload
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.designsystem.theme.Spacing
import ua.nails.core.model.AgentCommand
import ua.nails.core.model.AgentContext
import ua.nails.core.model.MicPressMode
import ua.nails.core.model.VoicePreferences
import ua.nails.core.network.ApiError
import ua.nails.core.network.Problem
import ua.nails.core.testing.FakeAgentRepository
import ua.nails.core.testing.FakeVoicePreferencesRepository
import ua.nails.core.ui.agent.AgentContextHolder
import ua.nails.core.ui.agent.LocalAgentContext
import ua.nails.core.ui.agent.ReportAgentContext
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.NetworkStatus

/**
 * Compose UI test of the microphone's state machine (plan 1.6.1, architecture 10.5, 10.11): the real button, the
 * recording panel and the assistant sheet with gestures — hold and release, a tap, sliding up to lock and left to
 * cancel, 60 s, the tap mode, the text field, «Повторити». The repository and the microphone are fakes, the timer runs
 * on Robolectric's clock. Robolectric SDK 36.
 */
@RunWith(RobolectricTestRunner::class)
class AgentUiTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val repository = FakeAgentRepository()
    private val recorder = FakeVoiceRecorder()
    private val permission = FakeMicPermission()
    private val dayContext = AgentContext(screen = AgentContext.SCREEN_DAY, date = LocalDate.of(2026, 12, 9))

    private fun show(mode: MicPressMode = MicPressMode.Hold, online: Boolean = true): AgentViewModel {
        val vm = AgentViewModel(
            repository = repository,
            recorder = recorder,
            permission = permission,
            clock = { SystemClock.uptimeMillis() },
            voicePreferences = FakeVoicePreferencesRepository(VoicePreferences(pressMode = mode)),
        )
        val holder = AgentContextHolder()
        compose.setContent {
            NailsTheme {
                CompositionLocalProvider(LocalAgentContext provides holder, LocalNetworkStatus provides NetworkStatus(online)) {
                    Box(Modifier.fillMaxSize()) {
                        ReportAgentContext(dayContext)
                        AgentMicButton(vm, Modifier.align(Alignment.BottomEnd))
                        AgentRecordingOverlay(vm, Modifier.align(Alignment.BottomCenter))
                    }
                    AgentLayer(vm)
                }
            }
        }
        compose.waitForIdle()
        return vm
    }

    /** Moves Robolectric's clock (the recording timer runs on it) and the frames with it. */
    private fun passMs(ms: Long) {
        shadowOf(Looper.getMainLooper()).idleFor(ms, TimeUnit.MILLISECONDS)
        compose.waitForIdle()
    }

    private fun micState(label: String) = compose.onNodeWithTag(TAG_MIC)
        .assert(SemanticsMatcher.expectValue(SemanticsProperties.StateDescription, label))

    private val lockPx get() = with(compose.density) { Spacing().voiceLockDistance.toPx() }
    private val cancelPx get() = with(compose.density) { Spacing().voiceCancelDistance.toPx() }

    @Test
    fun holdTalkAndReleaseSendsAndOpensTheSheet() {
        show()

        compose.onNodeWithTag(TAG_MIC).performTouchInput { down(center) }
        compose.waitForIdle()
        micState("Записую")
        compose.onNodeWithTag(TAG_RECORDING_OVERLAY).assertExists()
        compose.onNodeWithText("Відпустіть — надіслати · вгору — без утримання · вліво — скасувати").assertExists()
        passMs(3_000)
        compose.onNodeWithTag(TAG_RECORDING_TIMER).assertTextEquals("0:03")

        compose.onNodeWithTag(TAG_MIC).performTouchInput { up() }
        compose.waitForIdle()

        val sent = repository.sent.single() as AgentCommand.Voice
        assertEquals("the command carries the open screen", dayContext, sent.context)
        compose.onNodeWithTag(TAG_RECORDING_OVERLAY).assertDoesNotExist()
        compose.onNodeWithTag(TAG_SHEET).assertExists()
        compose.onNodeWithText("Голосова команда · 0:03").assertExists()
        compose.onNodeWithText("Надсилаю…").assertExists()
        micState("Надсилаю…")

        repository.accept(repository.lastId)
        compose.waitForIdle()
        compose.onNodeWithText("Розпізнаю команду…").assertExists()
    }

    @Test
    fun aShortTapOpensTheSheetWithTheHint() {
        show()

        compose.onNodeWithTag(TAG_MIC).performTouchInput {
            down(center)
            up()
        }
        compose.waitForIdle()

        assertTrue(repository.sent.isEmpty())
        compose.onNodeWithTag(TAG_SHEET).assertExists()
        compose.onNodeWithTag(TAG_NOTICE).assertExists()
        compose.onNodeWithText(
            "Затисніть кнопку мікрофона й говоріть, а коли закінчите — відпустіть. Якщо утримувати незручно, у «Налаштуваннях» → «Голос» оберіть «Натиснути, говорити, натиснути ще раз».",
        ).assertExists()
    }

    @Test
    fun slidingUpLocksTheRecordingAndSendSendsIt() {
        show()

        compose.onNodeWithTag(TAG_MIC).performTouchInput {
            down(center)
            moveBy(Offset(0f, -(lockPx + 10f)))
        }
        compose.waitForIdle()
        micState("Записую без утримання")
        compose.onNodeWithTag(TAG_MIC).performTouchInput { up() }
        passMs(2_000)
        compose.onNodeWithTag(TAG_RECORDING_OVERLAY).assertExists()
        assertTrue("releasing a locked recording does not send it", repository.sent.isEmpty())

        compose.onNodeWithTag(TAG_RECORDING_SEND).performClick()
        compose.waitForIdle()

        assertEquals(1, repository.sent.size)
        compose.onNodeWithTag(TAG_SHEET).assertExists()
    }

    @Test
    fun slidingLeftCancelsTheRecording() {
        show()

        compose.onNodeWithTag(TAG_MIC).performTouchInput {
            down(center)
            moveBy(Offset(-(cancelPx + 10f), 0f))
        }
        compose.waitForIdle()
        compose.onNodeWithTag(TAG_RECORDING_OVERLAY).assertDoesNotExist()
        passMs(1_000)
        compose.onNodeWithTag(TAG_MIC).performTouchInput { up() }
        compose.waitForIdle()

        assertTrue(repository.sent.isEmpty())
        assertEquals(1, recorder.cancelled)
        compose.onNodeWithTag(TAG_SHEET).assertDoesNotExist()
    }

    @Test
    fun theRecordingGoesByItselfAtSixtySeconds() {
        show()

        compose.onNodeWithTag(TAG_MIC).performTouchInput {
            down(center)
            moveBy(Offset(0f, -(lockPx + 10f)))
            up()
        }
        passMs(52_000)
        compose.onNodeWithText("Ще 8 с").assertExists()
        passMs(8_200)

        val sent = repository.sent.single() as AgentCommand.Voice
        assertEquals(60_000L, sent.audio.durationMs)
        compose.onNodeWithTag(TAG_SHEET).assertExists()
    }

    @Test
    fun tapModeStartsAndSendsWithTaps() {
        show(MicPressMode.Toggle)

        compose.onNodeWithTag(TAG_MIC).performClick()
        compose.waitForIdle()
        micState("Записую без утримання")
        compose.onNodeWithText("Натисніть «Надіслати», коли закінчите").assertExists()
        passMs(2_000)
        compose.onNodeWithTag(TAG_MIC).performClick()
        compose.waitForIdle()

        assertEquals(1, repository.sent.size)
    }

    @Test
    fun withoutThePermissionTheExplanationComesFirst() {
        permission.granted = false
        show()

        compose.onNodeWithTag(TAG_MIC).performTouchInput {
            down(center)
            up()
        }
        compose.waitForIdle()

        compose.onNodeWithText("Мікрофон для голосових команд").assertExists()
        compose.onNodeWithTag(TAG_PERMISSION_ALLOW).assertExists()
        compose.onNodeWithText("Не зараз").performClick()
        compose.waitForIdle()
        compose.onNodeWithText("Мікрофон для голосових команд").assertDoesNotExist()
        assertEquals(0, recorder.started)
        // Typed commands still work without the microphone.
        compose.onNodeWithTag(TAG_SHEET).assertExists()
        compose.onNodeWithText("Напишіть команду").assertExists()
    }

    @Test
    fun aTypedCommandGoesWithTheScreenAndAFailedOneHasRetry() {
        val vm = show()
        vm.openSheet()
        compose.waitForIdle()
        compose.onNodeWithText("Напишіть команду").assertExists()
        compose.onNodeWithText("Запиши Лену на 15:00 на манікюр").performClick()
        compose.onNodeWithTag(TAG_SEND).performClick()
        compose.waitForIdle()

        assertEquals(AgentCommand.Text("Запиши Лену на 15:00 на манікюр", dayContext), repository.sent.single())
        repository.fail(repository.lastId, AgentUpload.Failed(ApiError.Network(IOException("offline")), canRetry = true))
        compose.waitForIdle()
        compose.onNodeWithText("Немає зв’язку з сервером. Команду не надіслано.").assertExists()
        compose.onNodeWithTag(TAG_RETRY).performClick()
        assertEquals(listOf(repository.lastId), repository.retried)

        compose.onNodeWithTag(TAG_INPUT).performTextInput("що в мене завтра?")
        compose.onNodeWithTag(TAG_SEND).performClick()
        compose.waitForIdle()
        val limit = Problem(429, "ai_daily_limit", "Ліміт", "Денний ліміт AI вичерпано, він оновиться о 00:00. Дії можна виконати вручну.")
        repository.fail(repository.lastId, AgentUpload.Failed(ApiError.RateLimited(null, limit), canRetry = false))
        compose.waitForIdle()
        compose.onNodeWithText("Денний ліміт AI вичерпано, він оновиться о 00:00. Дії можна виконати вручну.").assertExists()
    }

    @Test
    fun offlineTheMicrophoneOfTheSheetAndTheFieldAreOff() {
        val vm = show(online = false)
        vm.openSheet()
        compose.waitForIdle()

        compose.onNodeWithText("Немає зв’язку: помічник працює лише з інтернетом.").assertExists()
        compose.onNodeWithTag(TAG_SHEET_MIC).assertIsNotEnabled()
        compose.onNodeWithTag(TAG_INPUT).assertIsNotEnabled()
    }
}
