package ua.nails.feature.stats

import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.v2.createComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performScrollToNode
import java.time.LocalDate
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.MembershipRole
import ua.nails.core.model.StaffMember
import ua.nails.core.model.TenantMode
import ua.nails.core.model.TenantUi
import ua.nails.core.testing.TestLanding
import ua.nails.core.testing.assertDrawnInEveryScheme

/**
 * «Статистика» on Robolectric SDK 36: the criterion of plan 1.4.5 — the statistics of sources shows `qr`, `link` and
 * `ig` apart — plus money, cancellations by who, the studio owner's chips and the credits in percent.
 */
@RunWith(RobolectricTestRunner::class)
class StatsUiTest {
    @get:Rule
    val compose = createComposeRule()

    private val december = StatsUiState(
        start = LocalDate.of(2026, 12, 1),
        today = LocalDate.of(2026, 12, 7),
        summary = TestLanding.stats(),
        usage = TestLanding.usage,
    )

    @Test
    fun sourcesShowQrLinkAndInstagramApart() {
        compose.setContent { NailsTheme { StatsScreen(december) } }

        compose.onNodeWithText("Грудень 2026").assertExists()
        compose.onNodeWithTag(TAG_STATS_NEXT).assertIsNotEnabled()
        compose.onNodeWithText("Залишилось 72%").assertExists()
        compose.onNodeWithTag(TAG_STATS_TOTAL).assertExists()
        compose.onNodeWithTag(TAG_STATS_LIST).performScrollToNode(hasTestTag(TAG_STATS_CANCELLED))
        compose.onNodeWithText("клієнтом 1 · майстром 1 · інше 0").assertExists()

        compose.onNodeWithTag(TAG_STATS_LIST).performScrollToNode(hasTestTag(TAG_STATS_REVENUE))
        compose.onNodeWithText("175 ₴", substring = true).assertExists()

        for ((tag, label, count) in listOf(
            Triple("web_qr", "Сторінка запису · QR-код", "3 · 13%"),
            Triple("web_link", "Сторінка запису · посилання", "2 · 9%"),
            Triple("web_ig", "Сторінка запису · Instagram", "1 · 4%"),
            Triple("web", "Сторінка запису", "4 · 18%"),
            Triple("staff_app", "Записав майстер", "12 · 54%"),
        )) {
            compose.onNodeWithTag(TAG_STATS_LIST).performScrollToNode(hasTestTag(TAG_SOURCE_PREFIX + tag))
            compose.onNode(hasTestTag(TAG_SOURCE_PREFIX + tag) and hasText(label, substring = false)).assertExists()
            compose.onNodeWithText(count).assertExists()
        }
    }

    @Test
    fun theStudioOwnerSeesMasterChipsAndAMasterDoesNot() {
        val owner = TenantUi(TenantMode.Studio, MembershipRole.Owner, "s1", listOf(StaffMember("s1", "Олена"), StaffMember("s2", "Ірина")))
        compose.setContent { NailsTheme { StatsScreen(december.copy(tenantUi = owner)) } }
        compose.onNodeWithText("Усі").assertExists()
        compose.onNodeWithTag(TAG_STATS_STAFF_PREFIX + "s2").assertExists()
    }

    @Test
    fun aStudioMasterSeesNoChips() {
        val master = TenantUi(TenantMode.Studio, MembershipRole.Master, "s2", listOf(StaffMember("s2", "Ірина")))
        compose.setContent { NailsTheme { StatsScreen(december.copy(tenantUi = master)) } }
        compose.onNodeWithText("Усі").assertDoesNotExist()
    }
}

/** «Статистика» in every color scheme, light and dark (plan 1.4.12 rule for key screens). */
@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(qualifiers = "w360dp-h640dp-xhdpi")
class StatsScreenshotTest {
    @get:Rule
    val compose = createComposeRule()

    @Test
    fun stats() = compose.assertDrawnInEveryScheme(name = "stats", accent = { primary }) {
        StatsScreen(
            StatsUiState(start = LocalDate.of(2026, 12, 1), today = LocalDate.of(2026, 12, 7), summary = TestLanding.stats(), usage = TestLanding.usage),
        )
    }
}
