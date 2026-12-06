package ua.nails.core.data

import android.content.Context
import android.graphics.Bitmap
import android.graphics.ImageDecoder
import android.util.Size
import androidx.core.net.toUri
import dagger.hilt.android.qualifiers.ApplicationContext
import java.io.ByteArrayOutputStream
import java.io.IOException
import javax.inject.Inject
import kotlin.math.max
import kotlin.math.roundToInt
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import ua.nails.core.model.PhotoUpload

/** A photo the master picked, ready for the server or the reason it cannot be sent. */
sealed interface PreparedPhoto {
    class Ready(val upload: PhotoUpload) : PreparedPhoto

    /** Smaller than [PhotoPreparer.MIN_SIDE_PX] on a side: the server would refuse it. */
    data object TooSmall : PreparedPhoto

    /** Not an image Android can read, or it is gone. */
    data object Unreadable : PreparedPhoto
}

/**
 * Turns a picked photo (`content://` of the system photo picker) into what the landing and portfolio API accept
 * (architecture 7.23: JPEG, PNG or WebP up to 8 MB, 320–6000 px). Every photo is decoded and saved again as JPEG:
 * HEIC of modern phones becomes JPEG (the server cannot read HEIC), EXIF with the location is not uploaded at all,
 * the rotation of the camera is applied, and the longest side is cut to [MAX_SIDE_PX] (the server keeps at most
 * 1600 px), so the upload is small on mobile data.
 */
interface PhotoPreparer {
    suspend fun prepare(uri: String): PreparedPhoto

    companion object {
        const val MIN_SIDE_PX = 320
        const val MAX_SIDE_PX = 2560
        const val JPEG_QUALITY = 90

        /** The decoded size: the same photo, the longest side at most [maxSide]. */
        fun targetSize(width: Int, height: Int, maxSide: Int = MAX_SIDE_PX): Pair<Int, Int> {
            val longest = max(width, height)
            if (longest <= maxSide) return width to height
            val scale = maxSide.toDouble() / longest
            return (width * scale).roundToInt().coerceAtLeast(1) to (height * scale).roundToInt().coerceAtLeast(1)
        }
    }
}

internal class AndroidPhotoPreparer @Inject constructor(
    @ApplicationContext private val context: Context,
) : PhotoPreparer {

    override suspend fun prepare(uri: String): PreparedPhoto = withContext(Dispatchers.Default) {
        var original: Size? = null
        val bitmap = try {
            ImageDecoder.decodeBitmap(ImageDecoder.createSource(context.contentResolver, uri.toUri())) { decoder, info, _ ->
                original = info.size
                val (width, height) = PhotoPreparer.targetSize(info.size.width, info.size.height)
                decoder.setTargetSize(width, height)
                decoder.allocator = ImageDecoder.ALLOCATOR_SOFTWARE
            }
        } catch (e: IOException) {
            return@withContext PreparedPhoto.Unreadable
        } catch (e: SecurityException) {
            return@withContext PreparedPhoto.Unreadable
        } catch (e: IllegalArgumentException) {
            return@withContext PreparedPhoto.Unreadable
        }
        try {
            val size = original
            if (size == null || minOf(size.width, size.height) < PhotoPreparer.MIN_SIDE_PX) return@withContext PreparedPhoto.TooSmall
            val bytes = ByteArrayOutputStream().use { out ->
                bitmap.compress(Bitmap.CompressFormat.JPEG, PhotoPreparer.JPEG_QUALITY, out)
                out.toByteArray()
            }
            PreparedPhoto.Ready(PhotoUpload(bytes, mimeType = "image/jpeg", fileName = "photo.jpg"))
        } finally {
            bitmap.recycle()
        }
    }
}
