package ua.nails.feature.services

import androidx.compose.ui.test.junit4.v2.createComposeRule
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode
import ua.nails.core.model.CatalogCategory
import ua.nails.core.model.CatalogItem
import ua.nails.core.model.Money
import ua.nails.core.model.Service
import ua.nails.core.model.ServiceKind
import ua.nails.core.testing.assertDrawnInEveryScheme

/** Screenshot test of «Послуги» (plan 1.4.4) in every color scheme, light and dark; the FAB is primaryContainer. */
@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(qualifiers = "w360dp-h640dp-xhdpi")
class ServicesScreenshotTest {
    @get:Rule
    val compose = createComposeRule()

    private val category = CatalogCategory(
        "cat-m",
        "manicure",
        "Манікюр",
        listOf(CatalogItem("ci-1", "manicure_with_gel_polish", "Манікюр із покриттям гель-лаком", "cat-m", ServiceKind.Main, listOf("гелька"))),
    )

    @Test
    fun services() = compose.assertDrawnInEveryScheme(name = "services", accent = { primaryContainer }) {
        ServicesScreen(
            ServicesUiState(
                isOwner = true,
                services = listOf(
                    Service("s-gel", ServiceKind.Main, "Манікюр з гель-лаком", 90, Money(65_000, "UAH"), false, true, 1, listOf("s-rem"), catalogCategoryId = "cat-m"),
                    Service("s-exp", ServiceKind.Main, "Експрес-манікюр", 45, Money(40_000, "UAH"), false, true, 2, emptyList(), catalogCategoryId = "cat-m"),
                    Service("s-rem", ServiceKind.Addon, "Зняття покриття", 15, Money(10_000, "UAH"), false, true, 3, emptyList(), isBookableOnline = false),
                    Service("s-combo", ServiceKind.Combo, "Манікюр і зняття", 105, Money(70_000, "UAH"), false, false, 4, emptyList(), comboItemIds = listOf("s-gel", "s-rem")),
                ),
                categories = listOf(category),
                loaded = true,
            ),
        )
    }
}
