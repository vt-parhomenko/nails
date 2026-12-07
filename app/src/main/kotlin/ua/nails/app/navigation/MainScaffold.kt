package ua.nails.app.navigation

import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.consumeWindowInsets
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.material3.Icon
import androidx.compose.material3.NavigationBar
import androidx.compose.material3.NavigationBarItem
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.viewmodel.navigation3.rememberViewModelStoreNavEntryDecorator
import androidx.navigation3.runtime.NavKey
import androidx.navigation3.runtime.entryProvider
import androidx.navigation3.runtime.rememberDecoratedNavEntries
import androidx.navigation3.runtime.rememberSaveableStateHolderNavEntryDecorator
import androidx.navigation3.ui.NavDisplay
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.ui.agent.AgentContextHolder
import ua.nails.core.ui.agent.LocalAgentContext
import ua.nails.core.ui.navigation.AppointmentKey
import ua.nails.core.ui.navigation.ClientKey
import ua.nails.core.ui.navigation.LocalNavigator
import ua.nails.core.ui.navigation.StatsKey
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.feature.agent.AgentLayer
import ua.nails.feature.agent.AgentMicButton
import ua.nails.feature.agent.AgentRecordingOverlay
import ua.nails.feature.agent.AgentUndoOverlay
import ua.nails.feature.agent.AgentViewModel
import ua.nails.feature.clients.ClientsKey
import ua.nails.core.ui.navigation.appSceneStrategies
import ua.nails.feature.clients.clientsEntries
import ua.nails.feature.rules.rulesEntries
import ua.nails.feature.schedule.AppointmentsKey
import ua.nails.feature.schedule.DayKey
import ua.nails.feature.schedule.TodayKey
import ua.nails.feature.schedule.WeekKey
import ua.nails.feature.schedule.scheduleEntries
import ua.nails.feature.services.servicesEntries
import ua.nails.feature.settings.MoreKey
import ua.nails.feature.settings.settingsEntries
import ua.nails.feature.stats.statsEntries

/**
 * Signed-in part of the app: bottom bar and the screens of the current tab (architecture 10.3), and the assistant over
 * them (plan 1.6.1): the microphone at the right end of the bottom bar, the recording panel above the bar, the assistant
 * sheet, the snackbar «Відмінити» after a plan was executed (plan 1.6.3). The microphone sits in the bar, not over the screen, so it never covers the tiles of the day grid, the
 * screens' own buttons («Новий запис», «Новий клієнт») or their snackbars; it is hidden on forms and offline (the
 * assistant works only online).
 */
@Composable
internal fun MainScaffold(pendingLink: AppLink? = null, onLinkOpened: () -> Unit = {}) {
    val navigation = rememberAppNavigationState()
    val agent: AgentViewModel = hiltViewModel()
    val agentContext = remember { AgentContextHolder() }
    LaunchedEffect(pendingLink) {
        if (pendingLink != null) {
            navigation.open(pendingLink)
            onLinkOpened()
        }
    }
    val showsMic = LocalNetworkStatus.current.isOnline && navigation.currentStack.last().showsMic()
    CompositionLocalProvider(LocalNavigator provides navigation, LocalAgentContext provides agentContext) {
        Scaffold(
            // Screens draw their own top bars and insets; this Scaffold only reserves the bottom bar.
            contentWindowInsets = WindowInsets(0),
            bottomBar = {
                NavigationBar {
                    TopLevelDestination.entries.forEach { tab ->
                        NavigationBarItem(
                            selected = tab == navigation.currentTab,
                            onClick = { navigation.selectTab(tab) },
                            icon = { Icon(tab.icon, contentDescription = null) },
                            label = { Text(stringResource(tab.label)) },
                            modifier = Modifier.testTag(tabTag(tab)),
                        )
                    }
                    if (showsMic) {
                        AgentMicButton(agent, modifier = Modifier.padding(horizontal = NailsTheme.spacing.small))
                    }
                }
            },
        ) { padding ->
            Box(
                modifier = Modifier
                    .padding(padding)
                    .consumeWindowInsets(padding)
                    .fillMaxSize(),
            ) {
                AppNavDisplay(navigation = navigation, modifier = Modifier.fillMaxSize())
                AgentRecordingOverlay(
                    viewModel = agent,
                    modifier = Modifier
                        .align(Alignment.BottomCenter)
                        .padding(NailsTheme.spacing.small),
                )
                AgentUndoOverlay(
                    viewModel = agent,
                    modifier = Modifier
                        .align(Alignment.BottomCenter)
                        .padding(NailsTheme.spacing.small),
                )
            }
        }
        AgentLayer(agent, onBook = navigation::navigate)
    }
}

/**
 * Screens with the microphone (architecture 10.3): the tabs and the screens that show data. Forms hide it: the
 * keyboard is up there and a command would compete with the form.
 */
private fun NavKey.showsMic(): Boolean = when (this) {
    TodayKey, ClientsKey, MoreKey -> true
    is DayKey, is WeekKey, is AppointmentsKey, is AppointmentKey, is ClientKey, StatsKey -> true
    else -> false
}

@Composable
private fun AppNavDisplay(navigation: AppNavigationState, modifier: Modifier = Modifier) {
    // Each feature registers its screens; features do not know each other (architecture 10.2).
    val entryProvider = remember {
        entryProvider<NavKey> {
            scheduleEntries()
            clientsEntries()
            servicesEntries()
            rulesEntries()
            statsEntries()
            settingsEntries()
        }
    }
    // Every stack is decorated all the time, so a tab keeps its screens' state and ViewModels while hidden;
    // a screen loses them only when it is popped (or on sign-out).
    val entriesByTab = navigation.stacks.mapValues { (_, stack) ->
        rememberDecoratedNavEntries(
            backStack = stack,
            entryDecorators = listOf(
                rememberSaveableStateHolderNavEntryDecorator<NavKey>(),
                rememberViewModelStoreNavEntryDecorator<NavKey>(),
            ),
            entryProvider = entryProvider,
        )
    }
    // Bottom sheets («Поділитись») and full-screen dialogs (its QR code) sit over the screens under them.
    val sceneStrategies = remember { appSceneStrategies<NavKey>() }
    NavDisplay(
        entries = navigation.visibleTabs.flatMap { entriesByTab.getValue(it) },
        modifier = modifier,
        sceneStrategies = sceneStrategies,
        onBack = { navigation.goBack() },
    )
}

internal fun tabTag(tab: TopLevelDestination) = "tab_${tab.name}"
