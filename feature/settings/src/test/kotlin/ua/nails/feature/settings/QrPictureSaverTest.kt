package ua.nails.feature.settings

import android.provider.MediaStore
import androidx.test.core.app.ApplicationProvider
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.GraphicsMode
import ua.nails.core.designsystem.theme.qrColors
import ua.nails.core.model.ColorSchemeName
import ua.nails.core.testing.TestShare

/** «Зберегти QR як картинку» (plan 1.4.10): a PNG into Pictures/<app name> through MediaStore, no storage permission. */
@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
class QrPictureSaverTest {
    @Test
    fun picturePngGoesToTheAppFolderOfPictures() = runTest {
        val context = ApplicationProvider.getApplicationContext<android.app.Application>()

        val uri = MediaStoreQrPictureSaver(context).save(TestShare.full, qrColors(ColorSchemeName.Violet))

        val insert = shadowOf(context.contentResolver).insertStatements.single()
        assertEquals(MediaStore.Images.Media.getContentUri(MediaStore.VOLUME_EXTERNAL_PRIMARY), insert.uri)
        val values = insert.contentValues
        assertEquals("image/png", values.getAsString(MediaStore.Images.Media.MIME_TYPE))
        val appName = context.applicationInfo.loadLabel(context.packageManager).toString()
        assertEquals("Pictures/$appName", values.getAsString(MediaStore.Images.Media.RELATIVE_PATH))
        assertTrue(values.getAsString(MediaStore.Images.Media.DISPLAY_NAME).matches(Regex("qr-\\d{8}-\\d{6}\\.png")))
        assertTrue("content uri $uri", uri.toString().startsWith("content://media/"))
        // Published (no longer pending) once written.
        val update = shadowOf(context.contentResolver).updateStatements.single()
        assertEquals(uri, update.uri)
        assertEquals(0, update.contentValues.getAsInteger(MediaStore.Images.Media.IS_PENDING))
    }
}
