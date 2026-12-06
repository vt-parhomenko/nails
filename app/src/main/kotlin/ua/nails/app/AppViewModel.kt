package ua.nails.app

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import dagger.hilt.android.lifecycle.HiltViewModel
import javax.inject.Inject
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.flow.stateIn
import ua.nails.core.data.SessionRepository

/** Whether the master is signed in; decides between "Вхід" and "Сьогодні". */
sealed interface AuthGate {
    data object Unknown : AuthGate
    data object SignedOut : AuthGate
    data object SignedIn : AuthGate
}

@HiltViewModel
class AppViewModel @Inject constructor(sessions: SessionRepository) : ViewModel() {
    val gate: StateFlow<AuthGate> = sessions.session
        .map { if (it == null) AuthGate.SignedOut else AuthGate.SignedIn }
        .stateIn(viewModelScope, SharingStarted.WhileSubscribed(5_000), AuthGate.Unknown)
}
