package ua.nails.app.navigation

import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.consumeWindowInsets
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
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.lifecycle.viewmodel.navigation3.rememberViewModelStoreNavEntryDecorator
import androidx.navigation3.runtime.NavKey
import androidx.navigation3.runtime.entryProvider
import androidx.navigation3.runtime.rememberDecoratedNavEntries
import androidx.navigation3.runtime.rememberSaveableStateHolderNavEntryDecorator
import androidx.navigation3.ui.NavDisplay
import ua.nails.core.ui.navigation.LocalNavigator
import ua.nails.core.ui.navigation.appSceneStrategies
import ua.nails.feature.clients.clientsEntries
import ua.nails.feature.rules.rulesEntries
import ua.nails.feature.schedule.scheduleEntries
import ua.nails.feature.services.servicesEntries
import ua.nails.feature.settings.settingsEntries
import ua.nails.feature.stats.statsEntries

/**
 * Signed-in part of the app: bottom bar and the screens of the current tab (architecture 10.3). The microphone
 * FAB over all tabs comes with the voice layer (milestone 1.6).
 */
@Composable
internal fun MainScaffold(pendingLink: AppLink? = null, onLinkOpened: () -> Unit = {}) {
    val navigation = rememberAppNavigationState()
    LaunchedEffect(pendingLink) {
        if (pendingLink != null) {
            navigation.open(pendingLink)
            onLinkOpened()
        }
    }
    CompositionLocalProvider(LocalNavigator provides navigation) {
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
                }
            },
        ) { padding ->
            AppNavDisplay(
                navigation = navigation,
                modifier = Modifier
                    .padding(padding)
                    .consumeWindowInsets(padding),
            )
        }
    }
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
