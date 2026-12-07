package ua.nails.core.designsystem.icon

import androidx.compose.material.icons.materialIcon
import androidx.compose.material.icons.materialPath
import androidx.compose.ui.graphics.vector.ImageVector

/**
 * Icons the Material core set lacks, drawn on the same 24 × 24 grid as the Material icons (QR code, today, download,
 * bar chart, image — as in Material Icons, Apache 2.0). Screens take icons from `Icons.*` or from here, never their own drawings.
 */
object NailsIcons {
    val QrCode: ImageVector by lazy {
        materialIcon(name = "Nails.QrCode") {
            materialPath {
                square(3f, 3f, 8f)
                square(13f, 3f, 8f)
                square(3f, 13f, 8f)
                for ((x, y) in listOf(13f to 13f, 15f to 15f, 13f to 17f, 15f to 19f, 17f to 17f, 17f to 13f, 19f to 15f, 19f to 19f)) {
                    moveTo(x, y)
                    horizontalLineToRelative(2f)
                    verticalLineToRelative(2f)
                    horizontalLineToRelative(-2f)
                    close()
                }
            }
        }
    }

    /** «Сьогодні»: a calendar page with the current day marked (Material "today"). */
    val Today: ImageVector by lazy {
        materialIcon(name = "Nails.Today") {
            materialPath {
                moveTo(19f, 3f)
                horizontalLineToRelative(-1f)
                verticalLineTo(1f)
                horizontalLineToRelative(-2f)
                verticalLineToRelative(2f)
                horizontalLineTo(8f)
                verticalLineTo(1f)
                horizontalLineTo(6f)
                verticalLineToRelative(2f)
                horizontalLineTo(5f)
                curveToRelative(-1.11f, 0f, -1.99f, 0.9f, -1.99f, 2f)
                lineTo(3f, 19f)
                curveToRelative(0f, 1.1f, 0.89f, 2f, 2f, 2f)
                horizontalLineToRelative(14f)
                curveToRelative(1.1f, 0f, 2f, -0.9f, 2f, -2f)
                verticalLineTo(5f)
                curveToRelative(0f, -1.1f, -0.9f, -2f, -2f, -2f)
                close()
                moveTo(19f, 19f)
                horizontalLineTo(5f)
                verticalLineTo(8f)
                horizontalLineToRelative(14f)
                verticalLineToRelative(11f)
                close()
                moveTo(7f, 10f)
                horizontalLineToRelative(5f)
                verticalLineToRelative(5f)
                horizontalLineTo(7f)
                close()
            }
        }
    }

    val Download: ImageVector by lazy {
        materialIcon(name = "Nails.Download") {
            materialPath {
                moveTo(5f, 20f)
                horizontalLineToRelative(14f)
                verticalLineToRelative(-2f)
                horizontalLineTo(5f)
                close()
                moveTo(19f, 9f)
                horizontalLineToRelative(-4f)
                verticalLineTo(3f)
                horizontalLineTo(9f)
                verticalLineToRelative(6f)
                horizontalLineTo(5f)
                lineToRelative(7f, 7f)
                close()
            }
        }
    }

    /** «Статистика»: bars of a chart (Material "bar_chart"). */
    val BarChart: ImageVector by lazy {
        materialIcon(name = "Nails.BarChart") {
            materialPath {
                for ((x, top, width) in listOf(Triple(5f, 9.2f, 3f), Triple(10.6f, 5f, 2.8f), Triple(16.2f, 13f, 2.8f))) {
                    moveTo(x, top)
                    horizontalLineToRelative(width)
                    verticalLineTo(19f)
                    horizontalLineTo(x)
                    close()
                }
            }
        }
    }

    /** A photo: the portfolio and the photos of the landing (Material "image"). */
    val Image: ImageVector by lazy {
        materialIcon(name = "Nails.Image") {
            materialPath {
                moveTo(21f, 19f)
                verticalLineTo(5f)
                curveToRelative(0f, -1.1f, -0.9f, -2f, -2f, -2f)
                horizontalLineTo(5f)
                curveToRelative(-1.1f, 0f, -2f, 0.9f, -2f, 2f)
                verticalLineToRelative(14f)
                curveToRelative(0f, 1.1f, 0.9f, 2f, 2f, 2f)
                horizontalLineToRelative(14f)
                curveToRelative(1.1f, 0f, 2f, -0.9f, 2f, -2f)
                close()
                moveTo(8.5f, 13.5f)
                lineToRelative(2.5f, 3.01f)
                lineTo(14.5f, 12f)
                lineToRelative(4.5f, 6f)
                horizontalLineTo(5f)
                lineToRelative(3.5f, -4.5f)
                close()
            }
        }
    }

    /** A break in the day grid (plan 1.4.13): a cup on a saucer (Material "free_breakfast"). */
    val Break: ImageVector by lazy {
        materialIcon(name = "Nails.Break") {
            materialPath {
                moveTo(20f, 3f)
                horizontalLineTo(4f)
                verticalLineToRelative(10f)
                curveToRelative(0f, 2.21f, 1.79f, 4f, 4f, 4f)
                horizontalLineToRelative(6f)
                curveToRelative(2.21f, 0f, 4f, -1.79f, 4f, -4f)
                verticalLineToRelative(-3f)
                horizontalLineToRelative(2f)
                curveToRelative(1.11f, 0f, 2f, -0.89f, 2f, -2f)
                verticalLineTo(5f)
                curveToRelative(0f, -1.11f, -0.89f, -2f, -2f, -2f)
                close()
                moveTo(20f, 8f)
                horizontalLineToRelative(-2f)
                verticalLineTo(5f)
                horizontalLineToRelative(2f)
                verticalLineToRelative(3f)
                close()
                moveTo(4f, 19f)
                horizontalLineToRelative(16f)
                verticalLineToRelative(2f)
                horizontalLineTo(4f)
                close()
            }
        }
    }

    /** The voice command button of the assistant (plan 1.6.1, Material "mic"). */
    val Mic: ImageVector by lazy {
        materialIcon(name = "Nails.Mic") {
            materialPath {
                moveTo(12f, 14f)
                curveToRelative(1.66f, 0f, 2.99f, -1.34f, 2.99f, -3f)
                lineTo(15f, 5f)
                curveToRelative(0f, -1.66f, -1.34f, -3f, -3f, -3f)
                reflectiveCurveTo(9f, 3.34f, 9f, 5f)
                verticalLineToRelative(6f)
                curveToRelative(0f, 1.66f, 1.34f, 3f, 3f, 3f)
                close()
                moveTo(17.3f, 11f)
                curveToRelative(0f, 3f, -2.54f, 5.1f, -5.3f, 5.1f)
                reflectiveCurveTo(6.7f, 14f, 6.7f, 11f)
                horizontalLineTo(5f)
                curveToRelative(0f, 3.41f, 2.72f, 6.23f, 6f, 6.72f)
                verticalLineTo(21f)
                horizontalLineToRelative(2f)
                verticalLineToRelative(-3.28f)
                curveToRelative(3.28f, -0.48f, 6f, -3.3f, 6f, -6.72f)
                horizontalLineToRelative(-1.7f)
                close()
            }
        }
    }
}

/** A finder square of a QR code: [size] outside, a hole and a 2 × 2 dot inside. */
private fun androidx.compose.ui.graphics.vector.PathBuilder.square(x: Float, y: Float, size: Float) {
    moveTo(x, y)
    horizontalLineToRelative(size)
    verticalLineToRelative(size)
    horizontalLineToRelative(-size)
    close()
    // Hole (drawn the other way round, so the even-odd/non-zero fill leaves it empty).
    moveTo(x + 2f, y + 2f)
    verticalLineToRelative(size - 4f)
    horizontalLineToRelative(size - 4f)
    verticalLineToRelative(-(size - 4f))
    close()
    moveTo(x + 3f, y + 3f)
    horizontalLineToRelative(2f)
    verticalLineToRelative(2f)
    horizontalLineToRelative(-2f)
    close()
}
