package ua.nails.app.navigation

import androidx.compose.runtime.mutableStateOf
import androidx.lifecycle.ViewModel
import androidx.lifecycle.ViewModelProvider
import androidx.navigation3.runtime.NavBackStack
import androidx.navigation3.runtime.NavKey
import kotlinx.serialization.Serializable
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotSame
import org.junit.Assert.assertSame
import org.junit.Assert.assertTrue
import org.junit.Test
import ua.nails.app.ScopedViewModelStores
import ua.nails.feature.schedule.TodayKey
import ua.nails.feature.settings.MoreKey

class AppNavigationStateTest {
    @Serializable
    private data class DetailsKey(val id: String) : NavKey

    private val state = AppNavigationState(
        stacks = mapOf(
            TopLevelDestination.Today to NavBackStack(TodayKey),
            TopLevelDestination.More to NavBackStack(MoreKey),
        ),
        currentTab = mutableStateOf(TopLevelDestination.Start),
    )

    private fun stack(tab: TopLevelDestination) = state.stacks.getValue(tab).toList()

    @Test
    fun eachTabKeepsItsOwnStack() {
        state.navigate(DetailsKey("a1"))
        state.selectTab(TopLevelDestination.More)
        state.navigate(DetailsKey("profile"))

        assertEquals(listOf(TodayKey, DetailsKey("a1")), stack(TopLevelDestination.Today))
        assertEquals(listOf(MoreKey, DetailsKey("profile")), stack(TopLevelDestination.More))
        assertEquals(listOf(TopLevelDestination.Today, TopLevelDestination.More), state.visibleTabs)

        state.selectTab(TopLevelDestination.Today)
        assertEquals("the stack is shown as it was left", listOf(TopLevelDestination.Today), state.visibleTabs)
        assertEquals(DetailsKey("a1"), stack(TopLevelDestination.Today).last())
    }

    @Test
    fun backPopsThenReturnsToTheStartTabThenLetsTheSystemClose() {
        state.selectTab(TopLevelDestination.More)
        state.navigate(DetailsKey("profile"))

        assertTrue(state.goBack())
        assertEquals(listOf(MoreKey), stack(TopLevelDestination.More))
        assertTrue(state.goBack())
        assertEquals(TopLevelDestination.Today, state.currentTab)
        assertFalse("at the root of the start tab the system handles back", state.goBack())
    }

    @Test
    fun reselectingTheCurrentTabReturnsToItsRoot() {
        state.navigate(DetailsKey("a1"))
        state.navigate(DetailsKey("a2"))

        state.selectTab(TopLevelDestination.Today)

        assertEquals(listOf(TodayKey), stack(TopLevelDestination.Today))
    }

    @Test
    fun screenViewModelsBelongToOneScope() {
        val stores = ScopedViewModelStores()
        val first = stores.storeFor("session-1")
        val model = ViewModelProvider.create(first, ViewModelProvider.NewInstanceFactory())[Probe::class.java]

        assertSame(first, stores.storeFor("session-1"))
        val second = stores.storeFor("session-2")

        assertNotSame(first, second)
        assertTrue("the previous sign-in's ViewModels are cleared", model.cleared)
    }

    class Probe : ViewModel() {
        var cleared = false

        override fun onCleared() {
            cleared = true
        }
    }
}
