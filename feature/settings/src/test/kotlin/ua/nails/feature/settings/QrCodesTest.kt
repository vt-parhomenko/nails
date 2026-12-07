package ua.nails.feature.settings

import android.graphics.Bitmap
import android.graphics.BitmapFactory
import com.google.zxing.BinaryBitmap
import com.google.zxing.DecodeHintType
import com.google.zxing.RGBLuminanceSource
import com.google.zxing.common.HybridBinarizer
import com.google.zxing.qrcode.QRCodeReader
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.GraphicsMode
import ua.nails.core.designsystem.theme.qrColors
import ua.nails.core.model.ColorSchemeName

/**
 * The QR code of «Поділитись» (plan 1.4.10): the printable PNG is 2048 × 2048 and decodes back into `qr_url`; so does
 * the code for the screen. Robolectric with native graphics: real bitmaps, fonts and PNG.
 */
@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
class QrCodesTest {
    private val qrUrl = "https://example.ua/olena-nails/book?src=qr"

    @Test
    fun printablePictureIsA2048SquarePngThatDecodesToTheQrUrl() {
        for (scheme in ColorSchemeName.entries) {
            val png = QrCodes.picturePng(qrUrl, "Онлайн-запис · Олена Манікюр", QrCodes.displayAddress(qrUrl), qrColors(scheme))

            assertTrue("PNG signature", png.take(8) == listOf(0x89, 0x50, 0x4E, 0x47, 0x0D, 0x0A, 0x1A, 0x0A).map { it.toByte() })
            val bitmap = BitmapFactory.decodeByteArray(png, 0, png.size)
            assertEquals(2048, bitmap.width)
            assertEquals(2048, bitmap.height)
            assertEquals("$scheme", qrUrl, decode(bitmap))
        }
    }

    @Test
    fun longCaptionShrinksInsteadOfCoveringTheCode() {
        val caption = "Онлайн-запис · " + "Студія манікюру та педикюру Олени Петренко на Подолі".repeat(2)
        val png = QrCodes.picturePng(qrUrl, caption, QrCodes.displayAddress(qrUrl), qrColors(ColorSchemeName.Violet))

        assertEquals(qrUrl, decode(BitmapFactory.decodeByteArray(png, 0, png.size)))
    }

    @Test
    fun screenCodeHasTheQuietZoneAndDecodesToTheQrUrl() {
        val bitmap = QrCodes.screenBitmap(qrUrl, qrColors(ColorSchemeName.Green))
        val modules = QrCodes.matrix(qrUrl).width

        assertEquals(modules + 2 * QrCodes.QUIET_ZONE, bitmap.width)
        // One pixel per module is too small for a camera; the screen scales it up without smoothing, as here.
        val scaled = Bitmap.createScaledBitmap(bitmap, bitmap.width * 10, bitmap.height * 10, false)
        assertEquals(qrUrl, decode(scaled))
    }

    @Test
    fun addressIsShownWithoutTheScheme() {
        assertEquals("example.ua/olena-nails/book?src=qr", QrCodes.displayAddress(qrUrl))
        assertEquals("the share sheet hides where clients come from", "example.ua/olena-nails/book", QrCodes.shortAddress(qrUrl))
    }

    @Test
    fun viberIsShownAsThePhoneOfTheChat() {
        assertEquals("+380 67 123 45 67", QrCodes.viberAddress("viber://chat?number=%2B380671234567"))
        assertEquals("invite.viber.com/?g2=abc", QrCodes.viberAddress("https://invite.viber.com/?g2=abc"))
        assertEquals("viber://chat?number=bad", QrCodes.viberAddress("viber://chat?number=bad"))
    }

    private fun decode(bitmap: Bitmap): String {
        val pixels = IntArray(bitmap.width * bitmap.height)
        bitmap.getPixels(pixels, 0, bitmap.width, 0, 0, bitmap.width, bitmap.height)
        val source = RGBLuminanceSource(bitmap.width, bitmap.height, pixels)
        return QRCodeReader().decode(BinaryBitmap(HybridBinarizer(source)), mapOf(DecodeHintType.TRY_HARDER to true)).text
    }
}
