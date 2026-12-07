package ua.nails.core.datastore

import androidx.datastore.core.DataStoreFactory
import androidx.datastore.core.handlers.ReplaceFileCorruptionHandler
import java.io.File
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.Job
import kotlinx.coroutines.cancel
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.test.UnconfinedTestDispatcher
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.rules.TemporaryFolder

@OptIn(ExperimentalCoroutinesApi::class)
class AppearanceStoreTest {
    @get:Rule
    val tmp = TemporaryFolder()

    private lateinit var file: File

    @Before
    fun setUp() {
        file = File(tmp.root, "appearance.json")
    }

    private fun CoroutineScope.store(): AppearanceStore = DataStoreAppearanceStore(
        DataStoreFactory.create(
            serializer = JsonSerializer(StoredAppearance.serializer(), StoredAppearance()),
            corruptionHandler = ReplaceFileCorruptionHandler { StoredAppearance() },
            scope = this,
            produceFile = { file },
        ),
    )

    @Test
    fun nothingChosenOnAFreshInstall() = runTest(UnconfinedTestDispatcher()) {
        val scope = CoroutineScope(coroutineContext + Job())
        assertEquals(StoredAppearance(), scope.store().appearance.first())
        scope.cancel()
    }

    @Test
    fun choiceSurvivesARestartAsPlainJson() = runTest(UnconfinedTestDispatcher()) {
        val first = CoroutineScope(coroutineContext + Job())
        val store = first.store()
        store.update { it.copy(colorScheme = "green") }
        store.update { it.copy(themeMode = "dark") }
        first.cancel()

        val second = CoroutineScope(coroutineContext + Job())
        assertEquals(StoredAppearance(colorScheme = "green", themeMode = "dark"), second.store().appearance.first())
        second.cancel()
        assertEquals("""{"color_scheme":"green","theme_mode":"dark"}""", file.readText())
    }

    @Test
    fun brokenFileFallsBackToDefaults() = runTest(UnconfinedTestDispatcher()) {
        file.writeText("{not json")
        val scope = CoroutineScope(coroutineContext + Job())
        assertEquals(StoredAppearance(), scope.store().appearance.first())
        scope.cancel()
    }

    @Test
    fun unknownFieldsOfANewerVersionAreIgnored() = runTest(UnconfinedTestDispatcher()) {
        file.writeText("""{"color_scheme":"blue","font_scale":1.2}""")
        val scope = CoroutineScope(coroutineContext + Job())
        assertEquals(StoredAppearance(colorScheme = "blue"), scope.store().appearance.first())
        scope.cancel()
    }
}
