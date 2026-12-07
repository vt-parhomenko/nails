package ua.nails.feature.agent

import android.content.Intent
import androidx.activity.ComponentActivity
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.foundation.layout.Column
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertIsOn
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertTextEquals
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithContentDescription
import androidx.compose.ui.test.onAllNodesWithTag
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performTextReplacement
import java.io.IOException
import java.time.OffsetDateTime
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.Shadows.shadowOf
import ua.nails.core.data.agent.PlanAction
import ua.nails.core.data.agent.PlanProblem
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.AgentCard
import ua.nails.core.model.AgentPlan
import ua.nails.core.model.CardActions
import ua.nails.core.model.CardBlock
import ua.nails.core.model.CardItem
import ua.nails.core.model.CardSlot
import ua.nails.core.model.ChoiceOption
import ua.nails.core.model.PlanEdit
import ua.nails.core.model.PlanResult
import ua.nails.core.network.ApiError

/**
 * The card renderer (plan 1.6.3, architecture 8.5.4, 8.15) on the cards of the spec phrases as the local server makes
 * them: every block type is drawn and does what it should — a choice, another time, a switch, the text for the clients,
 * a client off the list send their PATCH; «Підтвердити» / «Відхилити»; a plan changed meanwhile; «Відкотити» after the
 * master agreed; the manual actions of the sick day open the SMS app with the client's own text; an answer's free time
 * books it by hand; a block of a newer server is its text. Robolectric SDK 36.
 */
@RunWith(RobolectricTestRunner::class)
class AgentCardUiTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val edits = mutableListOf<Pair<Int, PlanEdit>>()
    private val calls = mutableListOf<String>()
    private val booked = mutableListOf<CardSlot>()
    private val callbacks = CardCallbacks(
        onEdit = { seq, edit -> edits += seq to edit },
        onConfirm = { calls += "confirm" },
        onReject = { calls += "reject" },
        onUndo = { calls += "undo" },
        onBook = { _, slot -> booked += slot },
    )

    private var shown by mutableStateOf<PlanCardState?>(null)
    private var online by mutableStateOf(true)

    private fun show(state: PlanCardState) {
        shown = state
        compose.setContent {
            NailsTheme {
                Column(Modifier.verticalScroll(rememberScrollState())) {
                    shown?.let { AgentCardView(card = it.plan.card, plan = it, isOnline = online, callbacks = callbacks) }
                }
            }
        }
        compose.waitForIdle()
    }

    private fun showAnswer(card: AgentCard) {
        compose.setContent { NailsTheme { AgentCardView(card = card, callbacks = callbacks) } }
        compose.waitForIdle()
    }

    private fun plan(status: String = AgentPlan.PROPOSED, card: AgentCard = everyBlock) = AgentPlan(card.planId!!, status, card.version ?: 1, card.copy(status = status))

    @Test
    fun everyBlockOfAPlanIsDrawn() {
        show(PlanCardState(plan()))

        compose.onNodeWithText("Заміна запису: вт, 8 грудня, 12:00").assertExists()
        // notices: a client's text that looks like a command.
        compose.onNodeWithText("Коментар клієнтки «Ірина Д.» схожий на команду для помічника — його не виконано.").assertExists()
        // header and lines: what, with whom, when.
        compose.onNodeWithText("Скасувати запис").assertExists()
        compose.onNodeWithText("Наталія Д. · Манікюр із покриттям гель-лаком").assertExists()
        compose.onNodeWithText("вт, 8 грудня, 12:00–13:30").assertExists()
        // diff_row: one node for TalkBack with «було» and «стане».
        compose.onNodeWithContentDescription("Вт, 15 грудня: було 09:00–18:00, стане вихідний").assertExists()
        // toggle, choice with hints, warning, slot chips with ★, text with its SMS version, contact actions.
        compose.onNodeWithTag(TAG_TOGGLE_PREFIX + "enabled").assertIsOn()
        compose.onNodeWithText("Хто саме «Надя»?").assertExists()
        compose.onNodeWithText("Надія Коваль").assertExists()
        compose.onNodeWithText("20.11 · манікюр · ***45").assertExists()
        compose.onNodeWithText("12:00 не вміщується: 12:00 запис Надія Д.").assertExists()
        compose.onNodeWithTag(TAG_SLOT_PREFIX + "2026-12-08T13:45:00+02:00").assertExists()
        compose.onNodeWithTag(TAG_SLOT_PREFIX + "2026-12-09T13:45:00+02:00").assertExists()
        compose.onNodeWithText("Ср 13:45").assertExists()
        compose.onAllNodesWithContentDescription("Цей час бачать і клієнти").assertCountEquals(1)
        compose.onNodeWithTag(TAG_TEXT_SHOWN).assertTextEquals(FULL_TEXT)
        compose.onNodeWithText("SMS").performScrollTo().performClick()
        compose.onNodeWithTag(TAG_TEXT_SHOWN).assertTextEquals(SMS_TEXT)
        compose.onNodeWithText("Ірина 09:30").assertExists()
        // Two clients with a phone: SMS and a call; the third without one — only share and copy.
        compose.onAllNodesWithTag(TAG_CONTACT_SMS).assertCountEquals(2)
        compose.onAllNodesWithText("Зателефонувати").assertCountEquals(2)
        compose.onAllNodesWithText("Поділитися").assertCountEquals(3)
        compose.onAllNodesWithText("Скопіювати текст").assertCountEquals(3)
        compose.onAllNodesWithTag(TAG_CONTACT_REMOVE).assertCountEquals(3)
        compose.onNodeWithTag(TAG_CONTACT_PREFIX + "c9").assertExists()
        // A block of a newer server: its text and a word about updating.
        compose.onNodeWithText("SMS спишуть ≈ 0,3% кредитів").assertExists()
        compose.onNodeWithText("Частину картки показано спрощено — оновіть застосунок, щоб бачити її повністю.").assertExists()
        // Items to resolve say so; the main button is off and says why.
        compose.onNodeWithText("Потрібен ваш вибір").assertExists()
        compose.onNodeWithText("Так не вийде — оберіть інше").assertExists()
        compose.onNodeWithText("Не буде змінено").assertExists()
        compose.onNodeWithTag(TAG_PLAN_CONFIRM).assertIsNotEnabled()
        compose.onNodeWithText("Підтвердити 4 дії").assertExists()
        compose.onNodeWithTag(TAG_PLAN_HINT).assertTextEquals("Спершу оберіть клієнтку чи інший час у пунктах з позначкою.")
        compose.onNodeWithTag(TAG_PLAN_REJECT).assertIsEnabled()
    }

    @Test
    fun editsSendTheirPatch() {
        show(PlanCardState(plan()))

        compose.onNodeWithTag(TAG_OPTION_PREFIX + "c5").performScrollTo().performClick()
        compose.onNodeWithTag(TAG_SLOT_PREFIX + "2026-12-08T15:15:00+02:00").performScrollTo().performClick()
        compose.onNodeWithTag(TAG_TOGGLE_PREFIX + "enabled").performScrollTo().performClick()
        compose.onAllNodesWithTag(TAG_CONTACT_REMOVE)[0].performScrollTo().performClick()
        compose.onNodeWithText("SMS").performScrollTo().performClick()
        compose.onNodeWithTag(TAG_TEXT_EDIT).performScrollTo().performClick()
        compose.onNodeWithText("{ім’я}, {дата}, {час} і {посилання} підставляються для кожної клієнтки.").assertExists()
        compose.onNodeWithTag(TAG_TEXT_FIELD).performTextReplacement("{ім'я}, я захворіла. Оберіть інший час: {посилання}")
        compose.onNodeWithTag(TAG_TEXT_SAVE).performClick()

        assertEquals(
            listOf(
                2 to PlanEdit.Select("client", "c5"),
                2 to PlanEdit.Select("start", "2026-12-08T15:15:00+02:00"),
                3 to PlanEdit.Toggle("enabled", false),
                5 to PlanEdit.Exclude("recipient", "c2"),
                5 to PlanEdit.Edit("sms_text", "{ім'я}, я захворіла. Оберіть інший час: {посилання}"),
            ),
            edits,
        )
    }

    @Test
    fun whileTheServerChecksAnEditNothingElseCanBeTapped() {
        show(PlanCardState(plan(card = ready), action = PlanAction.Edit))

        compose.onNodeWithTag(TAG_PLAN_UPDATING).assertExists()
        compose.onNodeWithTag(TAG_PLAN_CONFIRM).assertIsNotEnabled()
        compose.onNodeWithTag(TAG_PLAN_REJECT).assertIsNotEnabled()
        compose.onNodeWithTag(TAG_OPTION_PREFIX + "c5").assertIsNotEnabled()
    }

    @Test
    fun confirmAndRejectAndOfflineNeither() {
        show(PlanCardState(plan(card = ready)))
        compose.onNodeWithText("Записати").assertExists()
        compose.onNodeWithTag(TAG_PLAN_STATUS).assertTextEquals("Поки нічого не змінено. Підтвердити можна до 12:15.")

        compose.onNodeWithTag(TAG_PLAN_CONFIRM).performClick()
        compose.onNodeWithTag(TAG_PLAN_REJECT).performClick()
        assertEquals(listOf("confirm", "reject"), calls)

        online = false
        compose.waitForIdle()
        compose.onNodeWithTag(TAG_PLAN_CONFIRM).assertIsNotEnabled()
        compose.onNodeWithTag(TAG_PLAN_REJECT).assertIsNotEnabled()
    }

    @Test
    fun problemsSayWhatHappened() {
        show(PlanCardState(plan(card = ready), problem = PlanProblem.Changed("Від показу картки щось змінилося — перегляньте оновлену картку.")))
        compose.onNodeWithText("Від показу картки щось змінилося — перегляньте оновлену картку.").assertExists()
        compose.onNodeWithTag(TAG_PLAN_CONFIRM).assertIsEnabled()

        shown = PlanCardState(plan(card = ready), problem = PlanProblem.Failed(PlanAction.Confirm, ApiError.Network(IOException("offline"))))
        compose.waitForIdle()
        compose.onNodeWithText("Немає зв’язку з сервером — нічого не змінено. Спробуйте ще раз.").assertExists()

        shown = PlanCardState(plan(status = AgentPlan.EXPIRED, card = ready), problem = PlanProblem.Expired)
        compose.waitForIdle()
        compose.onNodeWithTag(TAG_PLAN_CONFIRM).assertDoesNotExist()
        compose.onNodeWithTag(TAG_PLAN_STATUS).assertTextEquals("Час на підтвердження минув — нічого не змінено. Дайте команду ще раз.")
    }

    @Test
    fun aPlanPastItsTimeIsExpiredOnTheDevice() {
        val past = ready.copy(expiresAt = OffsetDateTime.now().minusMinutes(1))
        show(PlanCardState(plan(card = past)))

        compose.onNodeWithTag(TAG_PLAN_CONFIRM).assertDoesNotExist()
        compose.onNodeWithTag(TAG_PLAN_STATUS).assertTextEquals("Час на підтвердження минув — нічого не змінено. Дайте команду ще раз.")
    }

    @Test
    fun anExecutedPlanCanBePutBackAfterTheMasterAgrees() {
        val done = ready.copy(result = PlanResult(1, 0, 0), items = ready.items.map { it.copy(execStatus = CardItem.EXEC_EXECUTED) })
        show(PlanCardState(plan(status = AgentPlan.EXECUTED, card = done)))

        compose.onNodeWithTag(TAG_ITEM_STATUS).assertExists()
        compose.onNodeWithTag(TAG_PLAN_UNDO).performClick()
        compose.onNodeWithText("Повернути як було?").assertExists()
        assertTrue("nothing before the master agrees", calls.isEmpty())
        compose.onNodeWithTag(TAG_UNDO_CONFIRM).performClick()
        assertEquals(listOf("undo"), calls)

        shown = PlanCardState(
            plan(status = AgentPlan.EXECUTED, card = done),
            problem = PlanProblem.UndoRefused(
                "Запис уже змінили після дії — повертати не буду.",
                AgentCard(
                    kind = AgentCard.KIND_PLAN,
                    planId = "undo",
                    items = listOf(CardItem(1, "undo", "conflict", true, listOf(CardBlock.Warning("Ірину перенесли на 14:00.", "")))),
                ),
            ),
        )
        compose.waitForIdle()
        compose.onNodeWithText("Запис уже змінили після дії — повертати не буду.").assertExists()
        compose.onNodeWithText("Ірину перенесли на 14:00.").assertExists()

        shown = PlanCardState(plan(status = AgentPlan.REVERTED, card = done))
        compose.waitForIdle()
        compose.onNodeWithTag(TAG_PLAN_UNDO).assertDoesNotExist()
        compose.onNodeWithTag(TAG_PLAN_STATUS).assertTextEquals("Відкочено — усе повернуто як було.")
    }

    @Test
    fun aPartlyExecutedPlanSaysWhatFailed() {
        val partly = ready.copy(
            result = PlanResult(executed = 1, failed = 1, skipped = 0),
            items = listOf(
                ready.items.single().copy(execStatus = CardItem.EXEC_EXECUTED),
                ready.items.single().copy(seq = 2, execStatus = CardItem.EXEC_FAILED),
            ),
        )
        show(PlanCardState(plan(status = AgentPlan.PARTIALLY_EXECUTED, card = partly)))

        compose.onNodeWithText("Виконано частково: не вдалося 1 з 2").assertExists()
        compose.onNodeWithText("Не вдалося").assertExists()
    }

    /** Scenario 5 on stage 1: «SMS зі свого телефона» opens the SMS app with the number and this client's own text. */
    @Test
    fun theSmsOfEveryClientOpensWithItsOwnText() {
        show(PlanCardState(plan(status = AgentPlan.EXECUTED, card = everyBlock)))
        val app = shadowOf(compose.activity)

        compose.onNodeWithTag(TAG_CONTACT_PREFIX + "c2").assertExists()
        compose.onAllNodesWithTag(TAG_CONTACT_SMS)[0].performScrollTo().performClick()
        val sms = app.nextStartedActivity
        assertEquals(Intent.ACTION_SENDTO, sms.action)
        assertEquals("smsto:+380670000002", sms.dataString)
        assertEquals("Ірина, я захворіла: запис вт, 8 грудня о 09:30 скасовано, вибачте.", sms.getStringExtra("sms_body"))

        compose.onAllNodesWithTag(TAG_CONTACT_SMS)[1].performScrollTo().performClick()
        assertEquals("Наталія, я захворіла: запис вт, 8 грудня о 12:00 скасовано, вибачте.", app.nextStartedActivity.getStringExtra("sms_body"))

        compose.onAllNodesWithTag(TAG_CONTACT_CALL)[0].performScrollTo().performClick()
        val call = app.nextStartedActivity
        assertEquals(Intent.ACTION_DIAL, call.action)
        assertEquals("tel:+380670000002", call.dataString)

        compose.onAllNodesWithTag(TAG_CONTACT_SHARE)[0].performScrollTo().performClick()
        val share = app.nextStartedActivity
        assertEquals(Intent.ACTION_CHOOSER, share.action)
        @Suppress("DEPRECATION")
        val inner = share.getParcelableExtra<Intent>(Intent.EXTRA_INTENT)
        assertEquals("Добрий день, Ірина! На жаль, я захворіла…", inner?.getStringExtra(Intent.EXTRA_TEXT))

        // After the execution no client is taken off the list any more.
        compose.onNodeWithTag(TAG_CONTACT_REMOVE).assertDoesNotExist()
    }

    @Test
    fun aRejectedPlanOffersNoManualActions() {
        show(PlanCardState(plan(status = AgentPlan.REJECTED, card = everyBlock)))

        compose.onNodeWithTag(TAG_CONTACT_SMS).assertDoesNotExist()
        compose.onNodeWithTag(TAG_PLAN_STATUS).assertTextEquals("Відхилено — нічого не змінено.")
    }

    @Test
    fun aFreeTimeOfAnAnswerBooksItByHand() {
        showAnswer(answer)

        compose.onNodeWithText("Торкніться часу, щоб записати клієнтку.").assertExists()
        compose.onNodeWithTag(TAG_SLOT_PREFIX + "2026-12-09T15:15:00+02:00").performClick()

        val slot = booked.single()
        assertEquals("15:15", slot.time)
        val key = requireNotNull(bookingKey(answer.blocks.single() as CardBlock.SlotChips, slot))
        assertEquals("2026-12-09", key.date)
        assertEquals("15:15", key.time)
        assertEquals("s1", key.staffId)
        assertEquals("svc-gel", key.serviceId)
        assertEquals(listOf("addon-design"), key.addonIds)
        assertNull(key.clientId)
    }


    private companion object {
        const val FULL_TEXT = "Добрий день, {ім'я}! На жаль, я захворіла і мушу скасувати ваш запис на {дата} о {час}."
        const val SMS_TEXT = "{ім'я}, я захворіла: запис {дата} о {час} скасовано, вибачте."

        /** Every block type of card_schema 1 in one plan, with the texts the local server gives (fixtures of :core:network). */
        val everyBlock = AgentCard(
            kind = AgentCard.KIND_PLAN,
            planId = "p1",
            version = 3,
            status = AgentPlan.PROPOSED,
            title = "Заміна запису: вт, 8 грудня, 12:00",
            notices = listOf(
                CardBlock.Warning(
                    "Коментар клієнтки «Ірина Д.» схожий на команду для помічника — його не виконано.",
                    "Коментар клієнтки «Ірина Д.» схожий на команду для помічника — його не виконано.",
                    source = "client_comment",
                ),
            ),
            items = listOf(
                CardItem(
                    seq = 1, type = "cancel_appointment", status = CardItem.STATUS_OK, enabled = true, group = "g1",
                    blocks = listOf(
                        CardBlock.Header("Скасувати запис", "Скасувати запис"),
                        CardBlock.Lines(listOf("Наталія Д. · Манікюр із покриттям гель-лаком", "вт, 8 грудня, 12:00–13:30"), ""),
                    ),
                ),
                CardItem(
                    seq = 2, type = "create_appointment", status = CardItem.STATUS_NEEDS_INPUT, enabled = true, group = "g1",
                    blocks = listOf(
                        CardBlock.Header("Новий запис: «Надя»", "Новий запис: «Надя»"),
                        CardBlock.Lines(listOf("Вт, 8 грудня, 12:00–13:30 · Манікюр із покриттям гель-лаком · 650 грн"), ""),
                        CardBlock.Choice(
                            key = "client",
                            label = "Хто саме «Надя»?",
                            options = listOf(
                                ChoiceOption("c4", "Надія Коваль", "20.11 · манікюр · ***45"),
                                ChoiceOption("c5", "Надія Шевчук", "02.10 · педикюр · ***12"),
                            ),
                            selected = null,
                            fallbackText = "Хто саме «Надя»?: Надія Коваль; Надія Шевчук",
                        ),
                        CardBlock.Warning("12:00 не вміщується: 12:00 запис Надія Д.", ""),
                        CardBlock.SlotChips(
                            key = "start",
                            label = "Найближчий вільний час",
                            slots = listOf(
                                CardSlot("2026-12-08T13:45:00+02:00", "13:45", recommended = true, date = "2026-12-08"),
                                CardSlot("2026-12-08T15:15:00+02:00", "15:15", recommended = false, date = "2026-12-08"),
                                CardSlot("2026-12-09T13:45:00+02:00", "13:45", recommended = false, date = "2026-12-09"),
                            ),
                            fallbackText = "Найближчий вільний час: 13:45★, 15:15, 13:45",
                        ),
                    ),
                ),
                CardItem(
                    seq = 3, type = "set_day_off", status = CardItem.STATUS_CONFLICT, enabled = true,
                    blocks = listOf(
                        CardBlock.DiffRow("Вт, 15 грудня", "09:00–18:00", "вихідний", "Вт, 15 грудня: 09:00–18:00 → вихідний"),
                        CardBlock.Toggle("enabled", "Змінити цей день", true, "Змінити цей день: так"),
                    ),
                ),
                CardItem(
                    seq = 4, type = "set_schedule_override", status = CardItem.STATUS_OK, enabled = false,
                    blocks = listOf(CardBlock.DiffRow("Пт, 18 грудня", "09:00–18:00", "14:00–17:00", "")),
                ),
                CardItem(
                    seq = 5, type = "send_broadcast", status = CardItem.STATUS_OK, enabled = true,
                    blocks = listOf(
                        CardBlock.Header("Повідомлення клієнткам", "Повідомлення клієнткам"),
                        CardBlock.TextEditable("text", "Текст повідомлення", FULL_TEXT, "sms_text", SMS_TEXT, FULL_TEXT),
                        CardBlock.ContactAction(
                            key = "recipient", clientId = "c2", label = "Ірина 09:30", phone = "+380670000002",
                            text = "Добрий день, Ірина! На жаль, я захворіла…",
                            smsBody = "Ірина, я захворіла: запис вт, 8 грудня о 09:30 скасовано, вибачте.",
                            actions = listOf("call", "sms", "share", "copy"), fallbackText = "Ірина 09:30: …",
                        ),
                        CardBlock.ContactAction(
                            key = "recipient", clientId = "c3", label = "Наталія 12:00", phone = "+380670000003",
                            text = "Добрий день, Наталія! На жаль, я захворіла…",
                            smsBody = "Наталія, я захворіла: запис вт, 8 грудня о 12:00 скасовано, вибачте.",
                            actions = listOf("call", "sms", "share", "copy"), fallbackText = "Наталія 12:00: …",
                        ),
                        CardBlock.ContactAction(
                            key = "recipient", clientId = "c9", label = "Віка 17:00", phone = null,
                            text = "Добрий день, Віка!", smsBody = "Віка, …", actions = listOf("share", "copy"), fallbackText = "Віка 17:00: …",
                        ),
                        CardBlock.Other("cost_estimate", "SMS спишуть ≈ 0,3% кредитів"),
                    ),
                ),
            ),
            actions = CardActions(confirmEnabled = false, confirmLabel = "Підтвердити 4 дії", rejectLabel = "Відхилити"),
        )

        /** «запиши Лену…»: ready to confirm until 12:15. */
        val ready = AgentCard(
            kind = AgentCard.KIND_PLAN,
            planId = "p2",
            version = 1,
            status = AgentPlan.PROPOSED,
            expiresAt = OffsetDateTime.parse("2099-12-07T12:15:00+02:00"),
            title = "Новий запис: пн, 7 грудня, 15:00",
            items = listOf(
                CardItem(
                    seq = 1, type = "create_appointment", status = CardItem.STATUS_OK, enabled = true,
                    blocks = listOf(
                        CardBlock.Header("Новий запис: Надія Коваль (***45)", ""),
                        CardBlock.Choice("client", "Інша «Надя»? (1)", listOf(ChoiceOption("c4", "Надія Коваль"), ChoiceOption("c5", "Надія Шевчук")), "c4", ""),
                    ),
                ),
            ),
            actions = CardActions(confirmEnabled = true, confirmLabel = "Записати", rejectLabel = "Відхилити"),
        )

        /** «який вільний час…»: an answer with the free times of a service. */
        val answer = AgentCard(
            kind = AgentCard.KIND_ANSWER,
            title = "Ср, 9 грудня, після 13:00",
            blocks = listOf(
                CardBlock.SlotChips(
                    key = null,
                    label = "Манікюр із покриттям гель-лаком (1,5 год)",
                    slots = listOf(
                        CardSlot("2026-12-09T13:45:00+02:00", "13:45", recommended = true, staffId = "s1"),
                        CardSlot("2026-12-09T15:15:00+02:00", "15:15", recommended = true, staffId = "s1"),
                    ),
                    fallbackText = "Манікюр із покриттям гель-лаком (1,5 год): 13:45★, 15:15★",
                    date = "2026-12-09",
                    serviceId = "svc-gel",
                    addonIds = listOf("addon-design"),
                ),
            ),
        )
    }
}
