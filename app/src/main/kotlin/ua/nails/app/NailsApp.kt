package ua.nails.app

import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewmodel.navigation3.rememberViewModelStoreNavEntryDecorator
import androidx.navigation3.runtime.NavKey
import androidx.navigation3.runtime.entryProvider
import androidx.navigation3.runtime.rememberNavBackStack
import androidx.navigation3.runtime.rememberSaveableStateHolderNavEntryDecorator
import androidx.navigation3.ui.NavDisplay
import ua.nails.feature.auth.LoginKey
import ua.nails.feature.auth.LoginRoute
import ua.nails.feature.schedule.TodayKey
import ua.nails.feature.schedule.TodayRoute

/**
 * Root navigation (Navigation 3, architecture 10.3). In this skeleton there are two destinations and the
 * back stack is driven by the session: signed out → [LoginKey], signed in → [TodayKey]. Bottom bar tabs
 * with a stack per tab come in plan task 1.4.1.
 */
@Composable
fun NailsApp(viewModel: AppViewModel = hiltViewModel()) {
    val gate by viewModel.gate.collectAsStateWithLifecycle()
    val start: NavKey = when (gate) {
        AuthGate.Unknown -> {
            Box(Modifier.fillMaxSize(), contentAlignment = Alignment.Center) { CircularProgressIndicator() }
            return
        }
        AuthGate.SignedOut -> LoginKey
        AuthGate.SignedIn -> TodayKey
    }
    val backStack = rememberNavBackStack(start)
    LaunchedEffect(start) {
        if (backStack.lastOrNull() != start) {
            backStack.clear()
            backStack.add(start)
        }
    }
    NavDisplay(
        backStack = backStack,
        onBack = { if (backStack.size > 1) backStack.removeAt(backStack.lastIndex) },
        entryDecorators = listOf(
            rememberSaveableStateHolderNavEntryDecorator(),
            rememberViewModelStoreNavEntryDecorator(),
        ),
        entryProvider = entryProvider {
            entry<LoginKey> { LoginRoute() }
            entry<TodayKey> { TodayRoute() }
        },
    )
}
