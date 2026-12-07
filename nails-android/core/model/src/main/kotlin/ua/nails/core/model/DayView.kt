package ua.nails.core.model

/**
 * How «Сьогодні» and a day of the week show the day (plan 1.4.13): the slot grid — the main view — or the list of
 * appointments. A setting of this device, kept on sign-out like the appearance; [key] is what is stored.
 */
enum class DayView(val key: String) {
    Grid("grid"),
    List("list"),
    ;

    companion object {
        val Default = Grid

        fun fromKey(key: String?): DayView = entries.firstOrNull { it.key == key } ?: Default
    }
}
