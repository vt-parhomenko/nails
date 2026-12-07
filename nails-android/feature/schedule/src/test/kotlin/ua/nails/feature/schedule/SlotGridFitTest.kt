package ua.nails.feature.schedule

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.geometry.Rect
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsNode
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.junit4.v2.createComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.performSemanticsAction
import androidx.compose.ui.text.TextLayoutResult
import java.time.Instant
import java.time.LocalDate
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.CalendarDay
import ua.nails.core.model.CalendarSlots
import ua.nails.core.model.Cached
import ua.nails.core.model.MembershipRole
import ua.nails.core.model.Money
import ua.nails.core.model.Service
import ua.nails.core.model.ServiceKind
import ua.nails.core.model.TenantMode
import ua.nails.core.model.TenantUi
import ua.nails.core.testing.TestDemoDay
import ua.nails.core.testing.TestDemoDay.KYIV
import ua.nails.core.testing.TestDemoDay.only
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.NetworkStatus
import ua.nails.core.ui.tenant.LocalTenantUi

/**
 * The day grid on the smallest phone of the screenshots (360 × 640 dp) with real text measurement (native graphics),
 * as the acceptance of plans 1.4.13–1.4.14 read the PNGs: the busy day of nine appointments ends above «Новий запис»,
 * so nothing is hidden without scrolling; when tiles do run on under it (the studio's two masters), the button folds
 * to its «+» and unfolds at the end of the grid; no word of a tile is cut in the middle («притриман/о»,
 * «Експрес-ма/нікюр»).
 */
@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(qualifiers = "w360dp-h640dp-xhdpi")
class SlotGridFitTest {
    @get:Rule
    val compose = createComposeRule()

    // 2026-12-07 01:14 in Kyiv: when the demo answers were recorded.
    private val recordedAt = Instant.parse("2026-12-06T23:14:00Z")

    private fun state(date: LocalDate, calendar: Map<LocalDate, CalendarDay>, slots: CalendarSlots, at: Instant = recordedAt) = TodayUiState(
        anchor = date,
        today = TestDemoDay.TODAY,
        zone = KYIV,
        now = at,
        cached = mapOf(date to Cached(calendar.getValue(date), recordedAt)),
        slots = mapOf(date to slots.only(date)),
        knownSteps = mapOf(TestDemoDay.STAFF_ID to KnownStep(45, 45)),
        // With services the grid has «Інша послуга» — a 48 dp button beside the line of the reference service.
        slotServices = listOf(
            Service("express", ServiceKind.Main, "Експрес-манікюр", 45, Money(30_000, "UAH"), false, true, 0, emptyList()),
            Service("gel", ServiceKind.Main, "Манікюр із покриттям гель-лаком", 90, Money(65_000, "UAH"), false, true, 1, emptyList()),
        ),
    )

    private fun show(state: TodayUiState, tenantUi: TenantUi = TenantUi.Solo) {
        compose.setContent {
            NailsTheme {
                CompositionLocalProvider(
                    LocalNetworkStatus provides NetworkStatus(isOnline = true),
                    LocalTenantUi provides tenantUi,
                ) {
                    TodayScreen(state = state.copy(tenantUi = tenantUi), onDayShown = {}, onRefresh = {})
                }
            }
        }
        compose.waitForIdle()
    }

    private fun button(): SemanticsNode = compose.onNodeWithTag(TAG_NEW_APPOINTMENT, useUnmergedTree = false).fetchSemanticsNode()

    private fun tiles(): List<SemanticsNode> = compose.onAllNodes(
        SemanticsMatcher("a tile of the grid") { node ->
            val tag = node.config.getOrNull(SemanticsProperties.TestTag).orEmpty()
            listOf(TAG_APPOINTMENT_PREFIX, TAG_SEAT_PREFIX, TAG_GAP_PREFIX, TAG_BREAK_PREFIX).any(tag::startsWith)
        },
    ).fetchSemanticsNodes()

    /** Every text on screen whose line ends inside a word, as «text: line end». */
    private fun wordsCut(): List<String> = compose.onAllNodes(SemanticsMatcher.keyIsDefined(SemanticsActions.GetTextLayoutResult), useUnmergedTree = true)
        .fetchSemanticsNodes()
        .flatMap { node ->
            val text = node.config.getOrNull(SemanticsProperties.Text)?.joinToString("") { it.text }.orEmpty()
            val layouts = mutableListOf<TextLayoutResult>()
            node.config[SemanticsActions.GetTextLayoutResult].action?.invoke(layouts)
            layouts.filter { it.endsALineInsideAWord(text) }.map { "$text: ${it.getLineEnd(0)}" }
        }

    @Test
    fun theBusyDayEndsAboveTheNewAppointmentButton() {
        show(state(TestDemoDay.GRID_DAY, TestDemoDay.calendar, TestDemoDay.slots))

        val fab = button().boundsInRoot
        val tiles = tiles()
        val hidden = tiles.filter { it.boundsInRoot.overlaps(fab) }.map { it.config[SemanticsProperties.TestTag] }

        // Nine appointments, the break, the open seat and the short window — every tile, none under the button.
        assertEquals(12, tiles.size)
        assertEquals(emptyList<String>(), hidden)
        compose.onNodeWithTag(TAG_GRID_SERVICE).assertExists()
        assertTrue("the button keeps its words", unfolded())
    }

    /** Unfolded: wider than high, its words on it and no separate name for TalkBack. */
    private fun unfolded(): Boolean = button().let { it.size.width > it.size.height && it.config.getOrNull(SemanticsProperties.ContentDescription) == null }

    @Test
    fun theButtonFoldsWhileTheGridRunsOnUnderItAndUnfoldsAtItsEnd() {
        val owner = TenantUi(TenantMode.Studio, MembershipRole.Owner, staff = TestDemoDay.STUDIO_STAFF)
        show(state(TestDemoDay.QUIET_DAY, TestDemoDay.studioCalendar, TestDemoDay.studioSlots), owner)

        // Folded: a square «+» with its name for TalkBack.
        assertFalse(unfolded())
        assertEquals(button().size.width, button().size.height)
        assertEquals(listOf("Новий запис"), button().config.getOrNull(SemanticsProperties.ContentDescription))

        // To the end of the grid: the button's place under the last row is free.
        compose.onNodeWithTag(TAG_GRID_LIST).performSemanticsAction(SemanticsActions.ScrollBy) { it(0f, SCROLL_TO_END) }
        compose.waitForIdle()

        assertTrue(unfolded())
        val fab = button().boundsInRoot
        assertEquals(emptyList<String>(), tiles().filter { it.boundsInRoot.overlaps(fab) }.map { it.config[SemanticsProperties.TestTag] })
    }

    @Test
    fun noWordIsCutOnTheBusyDay() {
        // «Експрес-манікюр» of every appointment: «Експрес-» / «манікюр», not «Експрес-ма» / «нікюр».
        show(state(TestDemoDay.GRID_DAY, TestDemoDay.calendar, TestDemoDay.slots))
        assertEquals(emptyList<String>(), wordsCut())
    }

    @Test
    fun noWordIsCutOnTheQuietDay() {
        // Seats held back by compaction: the short reason fits the cell («притриман/о» before).
        show(state(TestDemoDay.QUIET_DAY, TestDemoDay.calendar, TestDemoDay.slots))
        assertEquals(emptyList<String>(), wordsCut())
    }

    @Test
    fun noWordIsCutWithEveryReason() {
        show(state(TestDemoDay.TODAY, TestDemoDay.todayCalendar, TestDemoDay.todaySlots, at = TestDemoDay.todaySlots.asOf.toInstant()))
        assertEquals(emptyList<String>(), wordsCut())
    }
}

private const val SCROLL_TO_END = 100_000f

/** A letter or digit on both sides of a line break: the word is cut (a break after a hyphen or a space is fine). */
private fun TextLayoutResult.endsALineInsideAWord(text: String): Boolean = (0 until lineCount - 1).any { line ->
    val end = getLineEnd(line)
    end in 1 until text.length && text[end - 1].isLetterOrDigit() && text[end].isLetterOrDigit()
}

private fun Rect.overlaps(other: Rect): Boolean = left < other.right && other.left < right && top < other.bottom && other.top < bottom
