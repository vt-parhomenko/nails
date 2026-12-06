package ua.nails.app

import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isDialog
import androidx.compose.ui.test.junit4.v2.createEmptyComposeRule
import androidx.compose.ui.test.onAllNodesWithTag
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.test.core.app.ActivityScenario
import dagger.hilt.android.testing.HiltAndroidRule
import dagger.hilt.android.testing.HiltAndroidTest
import dagger.hilt.android.testing.HiltTestApplication
import javax.inject.Inject
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.filterNotNull
import kotlinx.coroutines.runBlocking
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import ua.nails.app.navigation.TopLevelDestination
import ua.nails.app.navigation.tabTag
import ua.nails.core.data.SessionRepository
import ua.nails.core.datastore.SessionStore
import ua.nails.core.datastore.ShareLinksStore
import ua.nails.core.datastore.StoredSession
import ua.nails.core.datastore.StoredShareLinks

/**
 * «Поділитись» in the real app (plan 1.4.10): the button on «Сьогодні» opens the bottom sheet over the day; without
 * the network the sheet and the full-screen QR code work from the stored answer; closing the QR code returns to the
 * sheet. The API here is a closed port, i.e. the app is offline. Robolectric SDK 36, real Hilt graph and DataStore.
 */
@HiltAndroidTest
@Config(application = HiltTestApplication::class)
@RunWith(RobolectricTestRunner::class)
class ShareAppTest {
    @get:Rule(order = 0)
    val hilt = HiltAndroidRule(this)

    @get:Rule(order = 1)
    val compose = createEmptyComposeRule()

    @Inject
    lateinit var sessions: SessionStore

    @Inject
    lateinit var sessionRepository: SessionRepository

    @Inject
    lateinit var shareLinks: ShareLinksStore

    private var scenario: ActivityScenario<MainActivity>? = null

    @Before
    fun setUp() = hilt.inject()

    @After
    fun tearDown() {
        scenario?.close()
    }

    private fun waitForText(text: String) = compose.waitUntil(timeoutMillis = 10_000) {
        compose.onAllNodesWithText(text).fetchSemanticsNodes().isNotEmpty()
    }

    private fun signIn() {
        runBlocking { sessions.save(StoredSession(token = "1|test", tenantName = "Майстер Альфа", timeZone = "Europe/Kyiv")) }
    }

    @Test
    fun offlineTheSheetAndTheQrCodeOpenFromTheStoredLinks() {
        signIn()
        val owner = runBlocking { sessionRepository.session.filterNotNull().first().key }
        runBlocking {
            shareLinks.save(
                StoredShareLinks(
                    owner = owner,
                    bookingUrl = "https://example.ua/alfa/book?src=link",
                    qrUrl = "https://example.ua/alfa/book?src=qr",
                    instagramBioUrl = "https://example.ua/alfa/book?src=ig",
                    landingUrl = "https://example.ua/alfa",
                    qrCaption = "Онлайн-запис · Майстер Альфа",
                    viberUrl = "viber://chat?number=%2B380671234567",
                ),
            )
        }
        scenario = ActivityScenario.launch(MainActivity::class.java)
        compose.waitUntil(timeoutMillis = 10_000) {
            compose.onAllNodesWithTag(tabTag(TopLevelDestination.Today)).fetchSemanticsNodes().isNotEmpty()
        }

        compose.onNodeWithContentDescription("Поділитись").performClick()
        waitForText("Надіслати посилання на запис")
        compose.onNodeWithText("example.ua/alfa/book?src=link").assertExists()
        compose.onNodeWithText("viber://chat?number=%2B380671234567").assertExists()
        compose.onNodeWithText("Додати Instagram у профілі").assertExists()

        compose.onNodeWithText("Показати QR-код").performClick()
        waitForText("example.ua/alfa/book?src=qr")
        // Over everything, the bottom bar included: its own dialog window on top of the sheet's.
        compose.onNode(hasText("example.ua/alfa/book?src=qr") and hasAnyAncestor(isDialog())).assertExists()
        compose.onAllNodes(isDialog()).fetchSemanticsNodes().let { assertEquals("the sheet and the QR code", 2, it.size) }
        compose.onNodeWithText("Онлайн-запис · Майстер Альфа").assertExists()

        // "Back" of the dialog window and the cross both pop the QR code; the sheet is still there.
        compose.onNodeWithContentDescription("Закрити").performClick()
        compose.waitUntil(timeoutMillis = 10_000) { compose.onAllNodesWithText("example.ua/alfa/book?src=qr").fetchSemanticsNodes().isEmpty() }
        compose.onNodeWithText("Надіслати посилання на запис").assertExists()
    }

    @Test
    fun neverLoadedAndOfflineTheSheetSaysSo() {
        signIn()
        scenario = ActivityScenario.launch(MainActivity::class.java)
        compose.waitUntil(timeoutMillis = 10_000) {
            compose.onAllNodesWithTag(tabTag(TopLevelDestination.Today)).fetchSemanticsNodes().isNotEmpty()
        }

        compose.onNodeWithContentDescription("Поділитись").performClick()

        compose.waitUntil(timeoutMillis = 10_000) {
            compose.onAllNodesWithText("Повторити").fetchSemanticsNodes().isNotEmpty()
        }
        compose.onAllNodesWithText("Надіслати посилання на запис").fetchSemanticsNodes().let { assertEquals(0, it.size) }
        compose.onAllNodes(hasTestTag("share_sheet")).fetchSemanticsNodes().let { assertEquals(1, it.size) }
    }
}
