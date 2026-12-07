package ua.nails.feature.clients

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
import androidx.compose.ui.test.performTextInput
import java.time.Instant
import java.time.LocalDate
import java.time.OffsetDateTime
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.Appointment
import ua.nails.core.model.AppointmentItem
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.Client
import ua.nails.core.model.MembershipRole
import ua.nails.core.model.MergedClient
import ua.nails.core.model.ServiceKind
import ua.nails.core.model.TenantMode
import ua.nails.core.model.TenantUi
import ua.nails.core.testing.TestCalendar.KYIV
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.NetworkStatus
import ua.nails.core.ui.network.TAG_OFFLINE_BANNER
import ua.nails.core.ui.tenant.LocalTenantUi

/**
 * The real client screens (plan 1.4.3, architecture 10.7, 10.8): offline every change is disabled and «Новий клієнт»
 * is hidden; the blacklist and merges are only for the owner. Robolectric SDK 36.
 */
@RunWith(RobolectricTestRunner::class)
class ClientsUiTest {
    @get:Rule
    val compose = createComposeRule()

    private val today = LocalDate.of(2026, 12, 7)
    private val olena = Client(
        id = "c1",
        displayName = "Олена Петренко",
        phone = "+380671234567",
        notes = "Алергія на гель",
        visitsCount = 5,
        completedVisitsCount = 3,
        noShowCount = 1,
        lastVisitAt = OffsetDateTime.parse("2026-12-05T10:00:00+02:00"),
        version = 2,
    )
    private val owner = TenantUi(TenantMode.Solo, MembershipRole.Owner)
    private val studioMaster = TenantUi(TenantMode.Studio, MembershipRole.Master)

    private fun cardState(client: Client = olena, merges: List<MergedClient> = emptyList()) = ClientUiState(
        zone = KYIV,
        today = today,
        client = client,
        isLoading = false,
        historyLoaded = true,
        merges = merges,
    )

    @Test
    fun listOfflineKeepsTheLoadedClientsAndHidesNewClient() {
        var online by mutableStateOf(false)
        val state = ClientsUiState(
            clients = listOf(olena, olena.copy(id = "c2", displayName = "Ірина", phone = null, isBlocked = true)),
            shown = ClientsRequest(ClientsFilter.All, null),
        )
        compose.setContent {
            NailsTheme {
                CompositionLocalProvider(LocalNetworkStatus provides NetworkStatus(online)) { ClientsScreen(state) }
            }
        }

        compose.onNodeWithTag(TAG_OFFLINE_BANNER).assertExists()
        compose.onNodeWithText("Олена Петренко").assertExists()
        compose.onNodeWithText("+380 67 123 45 67 · Записів: 5").assertExists()
        compose.onNodeWithText("У чорному списку").assertExists()
        compose.onNodeWithTag(TAG_NEW_CLIENT).assertDoesNotExist()

        online = true
        compose.onNodeWithTag(TAG_OFFLINE_BANNER).assertDoesNotExist()
        compose.onNodeWithTag(TAG_NEW_CLIENT).assertExists()
    }

    @Test
    fun newClientTakesTheTypedName() {
        var newName: String? = "unset"
        compose.setContent {
            NailsTheme {
                ClientsScreen(ClientsUiState(query = "Лєна", shown = ClientsRequest(ClientsFilter.All, "Лєна")), onNewClient = { newName = it })
            }
        }

        compose.onNodeWithText("Нікого не знайдено").assertExists()
        compose.onNodeWithTag(TAG_NEW_CLIENT).performClick()
        assertEquals("Лєна", newName)
    }

    @Test
    fun cardOfflineDisablesEveryChange() {
        var online by mutableStateOf(false)
        compose.setContent {
            NailsTheme {
                CompositionLocalProvider(LocalNetworkStatus provides NetworkStatus(online), LocalTenantUi provides owner) {
                    ClientScreen(cardState(olena.copy(isBlocked = true, blockedReason = "Не приходить")))
                }
            }
        }

        compose.onNodeWithTag(TAG_CLIENT_BOOK).assertIsNotEnabled()
        compose.onNodeWithTag(TAG_CLIENT_EDIT).assertIsNotEnabled()
        compose.onNodeWithTag(TAG_CLIENT_UNBLOCK).assertIsNotEnabled()
        compose.onNodeWithTag(TAG_CLIENT_CARD).performScrollToNode(hasTestTag(TAG_CLIENT_EDIT_NOTES))
        compose.onNodeWithText("Усього: 5 · виконано: 3 · неявок: 1").assertExists()
        compose.onNodeWithText("Останній візит: 5 грудня").assertExists()
        compose.onNodeWithTag(TAG_CLIENT_EDIT_NOTES).assertIsNotEnabled()
        compose.onNodeWithTag(TAG_CLIENT_MENU).performClick()
        compose.onNodeWithTag(TAG_CLIENT_MENU_BLOCK).assertIsNotEnabled()
        compose.onNodeWithTag(TAG_CLIENT_MENU_MERGE).assertIsNotEnabled()

        online = true
        compose.onNodeWithTag(TAG_CLIENT_BOOK).assertIsEnabled()
        compose.onNodeWithTag(TAG_CLIENT_UNBLOCK).assertIsEnabled()
    }

    @Test
    fun ownerBlocksWithAReason() {
        var blockedWith: String? = "unset"
        compose.setContent {
            NailsTheme {
                CompositionLocalProvider(LocalTenantUi provides owner) {
                    ClientScreen(cardState(), actions = ClientActions(onBlock = { blockedWith = it }))
                }
            }
        }

        compose.onNodeWithTag(TAG_CLIENT_MENU).performClick()
        compose.onNodeWithTag(TAG_CLIENT_MENU_BLOCK).performClick()
        compose.onNodeWithText("Додати в чорний список?").assertExists()
        compose.onNodeWithTag(TAG_CLIENT_BLOCK_REASON).performTextInput("Двічі не прийшла")
        compose.onNodeWithTag(TAG_CLIENT_DIALOG_CONFIRM).performClick()

        assertEquals("Двічі не прийшла", blockedWith)
    }

    @Test
    fun studioMasterSeesNoBlacklistOrMergeControls() {
        compose.setContent {
            NailsTheme {
                CompositionLocalProvider(LocalTenantUi provides studioMaster) {
                    ClientScreen(
                        cardState(
                            client = olena.copy(isBlocked = true),
                            merges = listOf(MergedClient("m1", "c1", "c2", "Лена", null, Instant.parse("2026-12-07T08:00:00Z"))),
                        ),
                    )
                }
            }
        }

        compose.onNodeWithTag(TAG_CLIENT_BLOCKED).assertExists()
        compose.onNodeWithTag(TAG_CLIENT_MENU).assertDoesNotExist()
        compose.onNodeWithTag(TAG_CLIENT_UNBLOCK).assertIsNotEnabled()
        compose.onNodeWithTag(TAG_CLIENT_REVERT_PREFIX + "m1").assertDoesNotExist()
        compose.onNodeWithTag(TAG_CLIENT_BOOK).assertIsEnabled()
    }

    @Test
    fun ownerRevertsAMergeAfterConfirming() {
        val merge = MergedClient("m1", "c1", "c2", "Лена", "+380671112233", Instant.parse("2026-12-07T08:00:00Z"))
        var reverted: MergedClient? = null
        compose.setContent {
            NailsTheme {
                CompositionLocalProvider(LocalTenantUi provides owner) {
                    ClientScreen(cardState(merges = listOf(merge)), actions = ClientActions(onRevertMerge = { reverted = it }))
                }
            }
        }

        compose.onNodeWithText("З «Лена»").assertExists()
        compose.onNodeWithText("+380 67 111 22 33 · 7 грудня").assertExists()
        compose.onNodeWithTag(TAG_CLIENT_REVERT_PREFIX + "m1").performClick()
        compose.onNodeWithText("Роз’єднати «Лена»?").assertExists()
        compose.onNodeWithTag(TAG_CLIENT_DIALOG_CONFIRM).performClick()

        assertEquals(merge, reverted)
    }

    @Test
    fun formOfflineCannotSave() {
        var online by mutableStateOf(false)
        compose.setContent {
            NailsTheme {
                CompositionLocalProvider(LocalNetworkStatus provides NetworkStatus(online)) {
                    ClientFormScreen(ClientFormUiState(isNew = true, name = "Олена"))
                }
            }
        }

        compose.onNodeWithTag(TAG_CLIENT_SAVE).assertIsNotEnabled()
        online = true
        compose.onNodeWithTag(TAG_CLIENT_SAVE).assertIsEnabled()
    }

    @Test
    fun mergeConfirmationSaysWhatStaysAndIsDisabledOffline() {
        var online by mutableStateOf(false)
        val state = ClientMergeUiState(
            target = olena,
            isLoading = false,
            query = "Олена",
            results = listOf(olena.copy(id = "c2", displayName = "Лена", phone = null)),
            selected = olena.copy(id = "c2", displayName = "Лена", phone = null),
        )
        compose.setContent {
            NailsTheme {
                CompositionLocalProvider(LocalNetworkStatus provides NetworkStatus(online)) { ClientMergeScreen(state) }
            }
        }

        compose.onNodeWithText("Об’єднати «Лена» з «Олена Петренко»?").assertExists()
        compose.onNodeWithTag(TAG_MERGE_CONFIRM).assertIsNotEnabled()
        online = true
        compose.onNodeWithTag(TAG_MERGE_CONFIRM).assertIsEnabled()
    }

    @Test
    fun historyRowsOpenTheAppointment() {
        val start = today.minusDays(2).atTime(10, 0).atZone(KYIV).toOffsetDateTime()
        val history = listOf(
            Appointment(
                id = "a1",
                status = AppointmentStatus.NoShow,
                startsAt = start,
                endsAt = start.plusHours(1),
                clientName = "Олена",
                clientPhone = null,
                items = listOf(AppointmentItem("s1", "Манікюр", ServiceKind.Main, 60, null)),
                totalPrice = null,
                clientComment = null,
                staffNote = null,
            ),
        )
        var opened: String? = null
        compose.setContent {
            NailsTheme {
                ClientScreen(cardState().copy(history = history), actions = ClientActions(onOpenAppointment = { opened = it }))
            }
        }

        compose.onNodeWithTag(TAG_CLIENT_CARD).performScrollToNode(hasTestTag(TAG_CLIENT_HISTORY_ROW_PREFIX + "a1"))
        compose.onNodeWithText("Неявка").assertExists()
        compose.onNodeWithTag(TAG_CLIENT_HISTORY_ROW_PREFIX + "a1").performClick()
        assertEquals("a1", opened)
    }
}
