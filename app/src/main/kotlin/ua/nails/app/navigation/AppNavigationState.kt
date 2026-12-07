package ua.nails.app.navigation

import androidx.compose.runtime.Composable
import androidx.compose.runtime.MutableState
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.navigation3.runtime.NavBackStack
import androidx.navigation3.runtime.NavKey
import androidx.navigation3.runtime.rememberNavBackStack
import ua.nails.core.ui.navigation.AppointmentFormKey
import ua.nails.core.ui.navigation.AppointmentKey
import ua.nails.core.ui.navigation.Navigator
import ua.nails.feature.schedule.DayKey
import ua.nails.feature.schedule.WeekKey

/**
 * A back stack per tab (Navigation 3, architecture 10.3). Stacks are saved state: they survive configuration
 * changes and process death; they are dropped on sign-out together with the signed-in part of the UI.
 */
@Stable
internal class AppNavigationState(
    val stacks: Map<TopLevelDestination, NavBackStack<NavKey>>,
    currentTab: MutableState<TopLevelDestination>,
) : Navigator {
    var currentTab: TopLevelDestination by currentTab
        private set

    private val currentStack: NavBackStack<NavKey> get() = stacks.getValue(currentTab)

    /**
     * Tabs whose entries are given to NavDisplay: the start tab under the current one, so predictive back from
     * the root of a tab shows the start tab underneath. Entries of other tabs keep their state and ViewModels.
     */
    val visibleTabs: List<TopLevelDestination>
        get() = if (currentTab == TopLevelDestination.Start) listOf(currentTab) else listOf(TopLevelDestination.Start, currentTab)

    /** Bottom bar tap: another tab shows its stack as it was left; the current tab returns to its root. */
    fun selectTab(tab: TopLevelDestination) {
        if (tab != currentTab) {
            currentTab = tab
            return
        }
        while (currentStack.size > 1) currentStack.removeAt(currentStack.lastIndex)
    }

    override fun navigate(key: NavKey) {
        currentStack.add(key)
    }

    /** A push or widget link (architecture 10.3): the "Сьогодні" tab, its root, the linked screen on top. */
    fun open(link: AppLink) {
        currentTab = TopLevelDestination.Start
        while (currentStack.size > 1) currentStack.removeAt(currentStack.lastIndex)
        when (link) {
            is AppLink.Appointment -> currentStack.add(AppointmentKey(link.id))
            is AppLink.Day -> currentStack.add(DayKey(link.date.toString()))
            is AppLink.Week -> currentStack.add(WeekKey(link.date.toString()))
            // The day under the form: closing it shows the day the seat was in.
            is AppLink.Book -> {
                currentStack.add(DayKey(link.date.toString()))
                currentStack.add(AppointmentFormKey(date = link.date.toString(), time = link.time.toString(), staffId = link.staffId))
            }
        }
    }

    override fun goBack(): Boolean = when {
        currentStack.size > 1 -> {
            currentStack.removeAt(currentStack.lastIndex)
            true
        }
        currentTab != TopLevelDestination.Start -> {
            currentTab = TopLevelDestination.Start
            true
        }
        else -> false
    }
}

@Composable
internal fun rememberAppNavigationState(): AppNavigationState {
    // Fixed set of tabs, so these remember calls always run in the same order.
    val stacks = TopLevelDestination.entries.associateWith { rememberNavBackStack(it.root) }
    val currentTab = rememberSaveable { mutableStateOf(TopLevelDestination.Start) }
    return remember { AppNavigationState(stacks, currentTab) }
}
