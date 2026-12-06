package ua.nails.feature.schedule

import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.pager.HorizontalPager
import androidx.compose.foundation.pager.rememberPagerState
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Scaffold
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TopAppBar
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalResources
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.LifecycleResumeEffect
import androidx.lifecycle.compose.LifecycleStartEffect
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import java.time.LocalDate
import java.time.temporal.ChronoUnit
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.emptyFlow
import kotlinx.coroutines.launch
import ua.nails.core.ui.format.UkFormats
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.OfflineBanner

/** Pages on each side of the anchor day: about two years of swiping. */
internal const val DAYS_EACH_SIDE = 365
internal const val PAGE_COUNT = DAYS_EACH_SIDE * 2 + 1
internal const val CENTER_PAGE = DAYS_EACH_SIDE

internal fun LocalDate.pageOf(date: LocalDate): Int =
    (CENTER_PAGE + ChronoUnit.DAYS.between(this, date)).toInt().coerceIn(0, PAGE_COUNT - 1)

internal fun LocalDate.dateOf(page: Int): LocalDate = plusDays((page - CENTER_PAGE).toLong())

@Composable
fun TodayRoute(viewModel: TodayViewModel = hiltViewModel()) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    // Visible = composed (top of the current tab) and the app in the foreground (architecture 10.7).
    LifecycleStartEffect(viewModel) {
        viewModel.onVisible()
        onStopOrDispose { viewModel.onHidden() }
    }
    LifecycleResumeEffect(viewModel) {
        viewModel.onResume()
        onPauseOrDispose { }
    }
    TodayScreen(
        state = state,
        effects = viewModel.effects,
        onDayShown = viewModel::onDayShown,
        onRefresh = viewModel::refresh,
    )
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun TodayScreen(
    state: TodayUiState,
    onDayShown: (LocalDate) -> Unit,
    onRefresh: (LocalDate) -> Unit,
    effects: Flow<TodayEffect> = emptyFlow(),
) {
    val anchor = state.anchor
    val zone = state.zone
    if (anchor == null || zone == null) {
        Box(Modifier.fillMaxSize(), contentAlignment = Alignment.Center) { CircularProgressIndicator() }
        return
    }
    val today = state.today ?: anchor
    val pagerState = rememberPagerState(initialPage = CENTER_PAGE) { PAGE_COUNT }
    val scope = rememberCoroutineScope()
    val shownDate = anchor.dateOf(pagerState.currentPage)
    val snackbars = remember { SnackbarHostState() }
    val resources = LocalResources.current

    LaunchedEffect(pagerState, anchor) {
        snapshotFlow { pagerState.settledPage }.collect { onDayShown(anchor.dateOf(it)) }
    }
    LaunchedEffect(effects) {
        effects.collect { effect ->
            when (effect) {
                is TodayEffect.ShowError -> snackbars.showSnackbar(resources.getString(effect.error.message))
            }
        }
    }

    Scaffold(
        topBar = {
            TopAppBar(
                title = { DayTitle(date = shownDate, today = today) },
                actions = {
                    if (shownDate != today) {
                        TextButton(
                            onClick = { scope.launch { pagerState.animateScrollToPage(anchor.pageOf(today)) } },
                            modifier = Modifier.testTag(TAG_GO_TODAY),
                        ) { Text(stringResource(R.string.today_go_today)) }
                    }
                },
            )
        },
        snackbarHost = { SnackbarHost(snackbars) },
    ) { padding ->
        Column(
            modifier = Modifier
                .padding(padding)
                .fillMaxSize(),
        ) {
            if (!LocalNetworkStatus.current.isOnline) {
                OfflineBanner(updatedAt = state.day(shownDate).updatedAt, zone = zone, today = today)
            }
            HorizontalPager(
                state = pagerState,
                modifier = Modifier
                    .fillMaxSize()
                    .testTag(TAG_PAGER),
                key = { it },
            ) { page ->
                val date = anchor.dateOf(page)
                DayPage(day = state.day(date), zone = zone, onRefresh = { onRefresh(date) })
            }
        }
    }
}

@Composable
private fun DayTitle(date: LocalDate, today: LocalDate) {
    val relative = when (ChronoUnit.DAYS.between(today, date)) {
        0L -> stringResource(R.string.today_title_today)
        1L -> stringResource(R.string.today_title_tomorrow)
        -1L -> stringResource(R.string.today_title_yesterday)
        else -> UkFormats.weekday(date)
    }
    Column {
        Text(relative, style = MaterialTheme.typography.titleLarge)
        Text(
            text = UkFormats.dayMonth(date, today),
            style = MaterialTheme.typography.bodyMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
    }
}

internal const val TAG_PAGER = "today_pager"
internal const val TAG_GO_TODAY = "today_go_today"
