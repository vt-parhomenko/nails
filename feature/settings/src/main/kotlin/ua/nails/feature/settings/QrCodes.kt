package ua.nails.feature.settings

import android.graphics.Bitmap
import android.graphics.Canvas
import android.graphics.Paint
import android.graphics.Typeface
import androidx.compose.ui.graphics.toArgb
import androidx.core.graphics.createBitmap
import com.google.zxing.BarcodeFormat
import com.google.zxing.EncodeHintType
import com.google.zxing.common.BitMatrix
import com.google.zxing.qrcode.QRCodeWriter
import com.google.zxing.qrcode.decoder.ErrorCorrectionLevel
import java.io.ByteArrayOutputStream
import java.net.URLDecoder
import ua.nails.core.designsystem.theme.QrColors
import ua.nails.core.model.UaPhone

/**
 * QR codes of «Поділитись» (architecture 10.10), made on the device with ZXing, so they work offline: error
 * correction M, a quiet zone of [QUIET_ZONE] modules, colors from the theme ([QrColors]: dark on light).
 */
internal object QrCodes {
    /** Modules of the code for [text], without the quiet zone. */
    fun matrix(text: String): BitMatrix = QRCodeWriter().encode(
        text,
        BarcodeFormat.QR_CODE,
        0,
        0,
        mapOf(
            EncodeHintType.ERROR_CORRECTION to ErrorCorrectionLevel.M,
            EncodeHintType.MARGIN to 0,
            EncodeHintType.CHARACTER_SET to Charsets.UTF_8.name(),
        ),
    )

    /**
     * The code for the screen: one pixel per module with the quiet zone; the screen scales it up without smoothing,
     * so the edges stay sharp at any size.
     */
    fun screenBitmap(text: String, colors: QrColors): Bitmap {
        val matrix = matrix(text)
        val side = matrix.width + 2 * QUIET_ZONE
        val dark = colors.modules.toArgb()
        val pixels = IntArray(side * side) { colors.background.toArgb() }
        for (y in 0 until matrix.height) {
            for (x in 0 until matrix.width) {
                if (matrix[x, y]) pixels[(y + QUIET_ZONE) * side + x + QUIET_ZONE] = dark
            }
        }
        return Bitmap.createBitmap(pixels, side, side, Bitmap.Config.ARGB_8888)
    }

    /**
     * The picture to save and print (architecture 10.10): PNG [PICTURE_SIZE] × [PICTURE_SIZE] px, the code on top,
     * [caption] and [address] centered under it; long lines get a smaller font so that they fit.
     */
    fun picturePng(text: String, caption: String, address: String, colors: QrColors): ByteArray {
        val bitmap = createBitmap(PICTURE_SIZE, PICTURE_SIZE)
        val canvas = Canvas(bitmap)
        canvas.drawColor(colors.background.toArgb())

        val matrix = matrix(text)
        val modules = matrix.width + 2 * QUIET_ZONE
        val modulePx = PICTURE_CODE_SIZE / modules
        val codeSide = modulePx * modules
        // Whole pixels only: a module edge on a half pixel leaves light seams that break the finder patterns.
        val left = (PICTURE_SIZE - codeSide) / 2 + QUIET_ZONE * modulePx
        val top = PICTURE_TOP + QUIET_ZONE * modulePx
        val dark = Paint().apply { color = colors.modules.toArgb() }
        for (y in 0 until matrix.height) {
            for (x in 0 until matrix.width) {
                if (matrix[x, y]) {
                    val l = (left + x * modulePx).toFloat()
                    val t = (top + y * modulePx).toFloat()
                    canvas.drawRect(l, t, l + modulePx, t + modulePx, dark)
                }
            }
        }

        var baseline = (PICTURE_TOP + codeSide).toFloat() + PICTURE_GAP
        baseline += drawCentered(canvas, caption, baseline, CAPTION_SIZE, colors.caption.toArgb(), Typeface.DEFAULT_BOLD)
        drawCentered(canvas, address, baseline + PICTURE_LINE_GAP, ADDRESS_SIZE, colors.address.toArgb(), Typeface.DEFAULT)

        return ByteArrayOutputStream().use { out ->
            bitmap.compress(Bitmap.CompressFormat.PNG, PNG_QUALITY, out)
            bitmap.recycle()
            out.toByteArray()
        }
    }

    /** Draws one line centered under [top]; returns the height it took. */
    private fun drawCentered(canvas: Canvas, line: String, top: Float, maxSize: Float, color: Int, typeface: Typeface): Float {
        val paint = Paint(Paint.ANTI_ALIAS_FLAG).apply {
            this.color = color
            this.typeface = typeface
            textAlign = Paint.Align.CENTER
            textSize = maxSize
        }
        val width = paint.measureText(line)
        if (width > PICTURE_TEXT_WIDTH) paint.textSize = maxSize * PICTURE_TEXT_WIDTH / width
        val ascent = -paint.ascent()
        canvas.drawText(line, PICTURE_SIZE / 2f, top + ascent, paint)
        return ascent + paint.descent()
    }

    /** A link as people read it: without `https://`. */
    fun displayAddress(url: String): String = url.removePrefix("https://").removePrefix("http://")

    /**
     * A link in a list of the share sheet, shorter still: without the `?src=` label of where clients come from (it is
     * still in what is sent) — `example.ua/olena/book`.
     */
    fun shortAddress(url: String): String = displayAddress(url).substringBefore('?')

    /** The master's Viber as people know it: the phone of a `viber://chat?number=…` link, otherwise the address. */
    fun viberAddress(url: String): String {
        if (!url.startsWith("viber://")) return displayAddress(url)
        val number = url.substringAfter("number=", "").substringBefore('&')
        val phone = runCatching { URLDecoder.decode(number, "UTF-8") }.getOrNull()?.let(UaPhone::normalize)
        return phone?.let(UaPhone::display) ?: url
    }

    /** The standard quiet zone around a QR code, in modules. */
    const val QUIET_ZONE = 4
    const val PICTURE_SIZE = 2048
    private const val PICTURE_CODE_SIZE = 1600
    private const val PICTURE_TOP = 64
    private const val PICTURE_GAP = 24f
    private const val PICTURE_LINE_GAP = 24f
    private const val PICTURE_TEXT_WIDTH = 1840f
    private const val CAPTION_SIZE = 96f
    private const val ADDRESS_SIZE = 64f
    private const val PNG_QUALITY = 100
}
