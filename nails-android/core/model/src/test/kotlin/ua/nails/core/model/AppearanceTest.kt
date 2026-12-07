package ua.nails.core.model

import org.junit.Assert.assertEquals
import org.junit.Test

class AppearanceTest {
    @Test
    fun newUserGetsVioletAsTheSystemSays() {
        assertEquals(Appearance(ColorSchemeName.Violet, ThemeMode.System), Appearance())
        assertEquals(ColorSchemeName.Violet, ColorSchemeName.fromKey(null))
        assertEquals(ThemeMode.System, ThemeMode.fromKey(null))
    }

    @Test
    fun keysAreStableAndUnknownOnesFallBackToDefaults() {
        // Stored on the device and shared with the web admin (milestone 3.2): renaming a key loses the user's choice.
        assertEquals(listOf("violet", "pink", "blue", "green", "neutral"), ColorSchemeName.entries.map { it.key })
        assertEquals(listOf("system", "light", "dark"), ThemeMode.entries.map { it.key })
        ColorSchemeName.entries.forEach { assertEquals(it, ColorSchemeName.fromKey(it.key)) }
        ThemeMode.entries.forEach { assertEquals(it, ThemeMode.fromKey(it.key)) }
        assertEquals(ColorSchemeName.Violet, ColorSchemeName.fromKey("orange"))
        assertEquals(ThemeMode.System, ThemeMode.fromKey("sepia"))
    }
}
