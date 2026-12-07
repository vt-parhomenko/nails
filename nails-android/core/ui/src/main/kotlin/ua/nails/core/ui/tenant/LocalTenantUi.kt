package ua.nails.core.ui.tenant

import androidx.compose.runtime.staticCompositionLocalOf
import ua.nails.core.model.TenantUi

/**
 * Solo/studio controls for the signed-in user (architecture 10.8), provided by `:app` from the session. Screens
 * show studio elements only when `LocalTenantUi.current.showsStudioControls`.
 */
val LocalTenantUi = staticCompositionLocalOf { TenantUi.Solo }
