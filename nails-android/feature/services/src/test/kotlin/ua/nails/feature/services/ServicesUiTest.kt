package ua.nails.feature.services

import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.junit4.v2.createComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollToNode
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.CatalogCategory
import ua.nails.core.model.CatalogItem
import ua.nails.core.model.Money
import ua.nails.core.model.Service
import ua.nails.core.model.ServiceKind
import ua.nails.core.model.StaffMember
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.NetworkStatus
import ua.nails.core.ui.network.TAG_OFFLINE_BANNER

/**
 * The real service screens (plan 1.4.4, architecture 10.7, 10.8): offline «Нова послуга» is hidden and saving is
 * disabled; a studio master sees services read-only. Robolectric SDK 36.
 */
@RunWith(RobolectricTestRunner::class)
class ServicesUiTest {
    @get:Rule
    val compose = createComposeRule()

    private val category = CatalogCategory(
        "cat-m",
        "manicure",
        "Манікюр",
        listOf(CatalogItem("ci-1", "manicure_with_gel_polish", "Манікюр із покриттям гель-лаком", "cat-m", ServiceKind.Main, listOf("гелька", "шелак"))),
    )
    private val gel = Service(
        id = "s-gel",
        kind = ServiceKind.Main,
        name = "Манікюр з гель-лаком",
        durationMin = 90,
        price = Money(65_000, "UAH"),
        priceIsFrom = false,
        isActive = true,
        position = 1,
        addonIds = listOf("s-rem"),
        catalogServiceId = "ci-1",
        catalogCategoryId = "cat-m",
        aliases = listOf("гелька"),
        version = 2,
    )
    private val removal = Service("s-rem", ServiceKind.Addon, "Зняття покриття", 15, Money(10_000, "UAH"), false, true, 2, emptyList(), isBookableOnline = false)
    private val combo = Service("s-combo", ServiceKind.Combo, "Манікюр і зняття", 105, Money(70_000, "UAH"), false, false, 3, emptyList(), comboItemIds = listOf("s-gel", "s-rem"))

    @Test
    fun listShowsGroupsKindsAndFlagsAndHidesNewServiceOffline() {
        var online by mutableStateOf(false)
        val state = ServicesUiState(isOwner = true, services = listOf(gel, removal, combo), categories = listOf(category), loaded = true)
        compose.setContent {
            NailsTheme {
                CompositionLocalProvider(LocalNetworkStatus provides NetworkStatus(online)) { ServicesScreen(state) }
            }
        }

        compose.onNodeWithTag(TAG_OFFLINE_BANNER).assertExists()
        compose.onNodeWithText("Манікюр").assertExists()
        compose.onNodeWithText("1 год 30 хв · 650 ₴").assertExists()
        compose.onNodeWithText("15 хв · 100 ₴ · Додаткова · Лише вручну").assertExists()
        compose.onNodeWithText("1 год 45 хв · 700 ₴ · Комбо: Манікюр з гель-лаком + Зняття покриття · Вимкнена").assertExists()
        compose.onNodeWithText("Інше").assertExists()
        compose.onNodeWithTag(TAG_SERVICE_NEW).assertDoesNotExist()
        compose.onNodeWithTag(TAG_SERVICE_MENU_PREFIX + "s-gel").assertIsNotEnabled()

        online = true
        compose.onNodeWithTag(TAG_SERVICE_NEW).assertExists()
        compose.onNodeWithTag(TAG_SERVICE_MENU_PREFIX + "s-gel").assertIsEnabled()
    }

    @Test
    fun aStudioMasterGetsNoMenuAndNoNewService() {
        val state = ServicesUiState(isOwner = false, services = listOf(gel), categories = listOf(category), loaded = true)
        compose.setContent { NailsTheme { ServicesScreen(state) } }

        compose.onNodeWithText("Послуги спільні для студії, змінює їх власник.").assertExists()
        compose.onNodeWithTag(TAG_SERVICE_NEW).assertDoesNotExist()
        compose.onNodeWithTag(TAG_SERVICE_MENU_PREFIX + "s-gel").assertDoesNotExist()
    }

    @Test
    fun aNewServiceStartsWithTheCatalogAndOwnService() {
        val picked = mutableListOf<String>()
        var own = 0
        val state = ServiceFormUiState(isNew = true, isOwner = true, isLoading = false, catalog = listOf(category), query = "шелак")
        compose.setContent {
            NailsTheme {
                ServiceFormScreen(state, actions = ServiceFormActions(onCatalogItem = { picked += it.id }, onOwn = { own++ }))
            }
        }

        compose.onNodeWithTag(TAG_CATALOG_SEARCH).assertExists()
        compose.onNodeWithTag(TAG_SERVICE_SAVE).assertDoesNotExist()
        compose.onNodeWithText("гелька, шелак").assertExists()
        compose.onNodeWithTag(TAG_CATALOG_ITEM_PREFIX + "manicure_with_gel_polish").performClick()
        compose.onNodeWithTag(TAG_CATALOG_OWN).performClick()
        assertEquals(listOf("ci-1"), picked)
        assertEquals(1, own)
    }

    @Test
    fun theFormSavesOnlyOnlineAndForTheOwnerWithMastersForAStudio() {
        var online by mutableStateOf(false)
        var owner by mutableStateOf(true)
        val staff = listOf(StaffMember("m1", "Олена"), StaffMember("m2", "Ірина"))
        compose.setContent {
            NailsTheme {
                CompositionLocalProvider(LocalNetworkStatus provides NetworkStatus(online)) {
                    val draft = ServiceDraft.of(gel, listOf(gel, removal, combo), staff, emptyMap())
                    ServiceFormScreen(
                        ServiceFormUiState(
                            isNew = false,
                            isOwner = owner,
                            choosing = false,
                            isLoading = false,
                            catalog = listOf(category),
                            services = listOf(gel, removal, combo),
                            staff = if (owner) staff else emptyList(),
                            base = gel,
                            draft = draft.copy(price = "700"),
                        ),
                    )
                }
            }
        }

        compose.onNodeWithText("З довідника: Манікюр із покриттям гель-лаком").assertExists()
        compose.onNodeWithText("Тип: Основна. Після створення він не змінюється.").assertExists()
        compose.onNodeWithTag(TAG_SERVICE_SAVE).assertIsNotEnabled()
        compose.onNodeWithTag(TAG_SERVICE_DELETE).assertIsNotEnabled()
        compose.onNodeWithTag(TAG_SERVICE_FORM).performScrollToNode(hasTestTag(TAG_ADDON_PREFIX + "s-rem"))
        compose.onNodeWithTag(TAG_SERVICE_FORM).performScrollToNode(hasTestTag(TAG_ALIAS_PREFIX + "гелька"))
        compose.onNodeWithTag(TAG_SERVICE_FORM).performScrollToNode(hasTestTag(TAG_STAFF_PREFIX + "m2"))

        online = true
        compose.onNodeWithTag(TAG_SERVICE_SAVE).assertIsEnabled()
        compose.onNodeWithTag(TAG_SERVICE_DELETE).assertIsEnabled()

        owner = false
        compose.onNodeWithTag(TAG_SERVICE_SAVE).assertDoesNotExist()
        compose.onNodeWithTag(TAG_SERVICE_DELETE).assertDoesNotExist()
        compose.onNodeWithTag(TAG_SERVICE_PRICE).assertIsNotEnabled()
    }
}
