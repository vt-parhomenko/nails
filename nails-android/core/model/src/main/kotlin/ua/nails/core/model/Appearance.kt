package ua.nails.core.model

/**
 * Color schemes of the app (ТЗ «Кольорові схеми», plan 1.4.12); the palettes live in `:core:designsystem`.
 * [key] is stable: it is stored on the device, and the web admin (milestone 3.2) uses the same names.
 */
enum class ColorSchemeName(val key: String) {
    Violet("violet"),
    Pink("pink"),
    Blue("blue"),
    Green("green"),
    Neutral("neutral"),
    ;

    companion object {
        /** What a new user sees: violet, the accent of the booking page. */
        val Default = Violet

        /** Unknown or missing keys (a scheme removed in a later version) fall back to [Default]. */
        fun fromKey(key: String?): ColorSchemeName = entries.firstOrNull { it.key == key } ?: Default
    }
}

/** Light, dark or as the system says (plan 1.4.12). [key] is stored on the device. */
enum class ThemeMode(val key: String) {
    System("system"),
    Light("light"),
    Dark("dark"),
    ;

    companion object {
        val Default = System

        fun fromKey(key: String?): ThemeMode = entries.firstOrNull { it.key == key } ?: Default
    }
}

/** How the app looks on this device; not tied to the account, so it survives sign-out. */
data class Appearance(
    val colorScheme: ColorSchemeName = ColorSchemeName.Default,
    val themeMode: ThemeMode = ThemeMode.Default,
)

/**
 * Who turns speech into text (ТЗ «Голос», architecture 8.3): the server model (better with surzhyk) or the speech
 * recognition built into Android. [key] is stored on the device.
 */
enum class SpeechRecognition(val key: String) {
    Server("server"),
    Device("device"),
    ;

    companion object {
        val Default = Server

        fun fromKey(key: String?): SpeechRecognition = entries.firstOrNull { it.key == key } ?: Default
    }
}

/** How the microphone button records (architecture 10.5): hold to talk, or tap to start and tap to stop (TalkBack). */
enum class MicPressMode(val key: String) {
    Hold("hold"),
    Toggle("toggle"),
    ;

    companion object {
        val Default = Hold

        fun fromKey(key: String?): MicPressMode = entries.firstOrNull { it.key == key } ?: Default
    }
}

/**
 * Voice settings of this device (plan 1.4.5, a stub until the voice layer of milestone 1.6 reads them). Not tied to
 * the account, like [Appearance].
 */
data class VoicePreferences(
    val recognition: SpeechRecognition = SpeechRecognition.Default,
    val pressMode: MicPressMode = MicPressMode.Default,
)
