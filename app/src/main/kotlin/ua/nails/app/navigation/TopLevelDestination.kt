package ua.nails.app.navigation

import androidx.annotation.StringRes
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.DateRange
import androidx.compose.material.icons.filled.Menu
import androidx.compose.material.icons.filled.Person
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.navigation3.runtime.NavKey
import ua.nails.app.R
import ua.nails.feature.clients.ClientsKey
import ua.nails.feature.schedule.TodayKey
import ua.nails.feature.settings.MoreKey

/**
 * Bottom bar tabs (architecture 10.3), each with its own back stack. The first one is the start tab: "back" from
 * the root of another tab returns to it.
 *
 * Architecture order: «Сьогодні» | «Розмови» | «Клієнти» | «Ще». A tab appears together with its screen
 * («Клієнти» came with plan task 1.4.3); «Розмови» (stage 2) goes between «Сьогодні» and «Клієнти».
 */
internal enum class TopLevelDestination(
    val root: NavKey,
    @param:StringRes val label: Int,
    val icon: ImageVector,
) {
    Today(TodayKey, R.string.tab_today, Icons.Filled.DateRange),
    Clients(ClientsKey, R.string.tab_clients, Icons.Filled.Person),
    More(MoreKey, R.string.tab_more, Icons.Filled.Menu),
    ;

    companion object {
        val Start = entries.first()
    }
}
