package ua.nails.feature.schedule

import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.pager.HorizontalPager
import androidx.compose.foundation.pager.rememberPagerState
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.MoreVert
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.DropdownMenu
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TopAppBar
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.LifecycleResumeEffect
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import java.time.LocalDate
import java.time.temporal.ChronoUnit
import kotlinx.coroutines.launch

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
    LifecycleResumeEffect(viewModel) {
        viewModel.onResume()
        onPauseOrDispose { }
    }
    TodayScreen(
        state = state,
        onDayShown = viewModel::onDayShown,
        onRefresh = viewModel::refresh,
        onLogout = viewModel::logout,
    )
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun TodayScreen(
    state: TodayUiState,
    onDayShown: (LocalDate) -> Unit,
    onRefresh: (LocalDate) -> Unit,
    onLogout: () -> Unit,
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

    LaunchedEffect(pagerState, anchor) {
        snapshotFlow { pagerState.settledPage }.collect { onDayShown(anchor.dateOf(it)) }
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
                    OverflowMenu(onLogout = onLogout)
                },
            )
        },
    ) { padding ->
        HorizontalPager(
            state = pagerState,
            modifier = Modifier
                .padding(padding)
                .fillMaxSize()
                .testTag(TAG_PAGER),
            key = { it },
        ) { page ->
            val date = anchor.dateOf(page)
            DayPage(day = state.day(date), zone = zone, onRefresh = { onRefresh(date) })
        }
    }
}

@Composable
private fun DayTitle(date: LocalDate, today: LocalDate) {
    val relative = when (ChronoUnit.DAYS.between(today, date)) {
        0L -> stringResource(R.string.today_title_today)
        1L -> stringResource(R.string.today_title_tomorrow)
        -1L -> stringResource(R.string.today_title_yesterday)
        else -> DateFormats.weekday(date)
    }
    Column {
        Text(relative, style = MaterialTheme.typography.titleLarge)
        Text(
            text = DateFormats.dayMonth(date, today),
            style = MaterialTheme.typography.bodyMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
        )
    }
}

@Composable
private fun OverflowMenu(onLogout: () -> Unit) {
    var expanded by rememberSaveable { mutableStateOf(false) }
    Box {
        IconButton(onClick = { expanded = true }, modifier = Modifier.testTag(TAG_MENU)) {
            Icon(Icons.Filled.MoreVert, contentDescription = stringResource(R.string.today_menu))
        }
        DropdownMenu(expanded = expanded, onDismissRequest = { expanded = false }) {
            DropdownMenuItem(
                text = { Text(stringResource(R.string.today_logout)) },
                onClick = {
                    expanded = false
                    onLogout()
                },
            )
        }
    }
}

internal const val TAG_PAGER = "today_pager"
internal const val TAG_GO_TODAY = "today_go_today"
internal const val TAG_MENU = "today_menu"
