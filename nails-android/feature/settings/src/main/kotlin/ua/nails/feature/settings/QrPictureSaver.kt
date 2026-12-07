package ua.nails.feature.settings

import android.content.ContentValues
import android.content.Context
import android.net.Uri
import android.os.Environment
import android.provider.MediaStore
import dagger.Binds
import dagger.Module
import dagger.hilt.InstallIn
import dagger.hilt.android.qualifiers.ApplicationContext
import dagger.hilt.components.SingletonComponent
import java.io.IOException
import java.time.LocalDateTime
import java.time.format.DateTimeFormatter
import javax.inject.Inject
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import ua.nails.core.designsystem.theme.QrColors
import ua.nails.core.model.TenantShare

/** «Зберегти QR як картинку» (architecture 10.10): the printable picture in the gallery. */
interface QrPictureSaver {
    /** Returns the picture's `content://` address, for «Поділитися» after saving. */
    suspend fun save(share: TenantShare, colors: QrColors): Uri
}

/**
 * PNG 2048 × 2048 ([QrCodes.picturePng]) into `Pictures/<назва застосунку>` through MediaStore. Since API 29 (our
 * minimum) an app adds its own pictures there without any storage permission.
 */
internal class MediaStoreQrPictureSaver @Inject constructor(
    @param:ApplicationContext private val context: Context,
) : QrPictureSaver {
    override suspend fun save(share: TenantShare, colors: QrColors): Uri {
        val png = withContext(Dispatchers.Default) {
            QrCodes.picturePng(share.qrUrl, share.qrCaption, QrCodes.displayAddress(share.qrUrl), colors)
        }
        return withContext(Dispatchers.IO) { write(png) }
    }

    private fun write(png: ByteArray): Uri {
        val resolver = context.contentResolver
        val appName = context.applicationInfo.loadLabel(context.packageManager).toString()
        val values = ContentValues().apply {
            put(MediaStore.Images.Media.DISPLAY_NAME, "qr-${LocalDateTime.now().format(FILE_TIME)}.png")
            put(MediaStore.Images.Media.MIME_TYPE, "image/png")
            put(MediaStore.Images.Media.RELATIVE_PATH, "${Environment.DIRECTORY_PICTURES}/$appName")
            put(MediaStore.Images.Media.IS_PENDING, 1)
        }
        val uri = resolver.insert(MediaStore.Images.Media.getContentUri(MediaStore.VOLUME_EXTERNAL_PRIMARY), values)
            ?: throw IOException("MediaStore refused the picture")
        try {
            val out = resolver.openOutputStream(uri) ?: throw IOException("No stream for $uri")
            out.use { it.write(png) }
            resolver.update(uri, ContentValues().apply { put(MediaStore.Images.Media.IS_PENDING, 0) }, null, null)
        } catch (e: IOException) {
            resolver.delete(uri, null, null)
            throw e
        }
        return uri
    }

    private companion object {
        val FILE_TIME: DateTimeFormatter = DateTimeFormatter.ofPattern("yyyyMMdd-HHmmss")
    }
}

@Module
@InstallIn(SingletonComponent::class)
internal interface ShareModule {
    @Binds
    fun qrPictureSaver(impl: MediaStoreQrPictureSaver): QrPictureSaver
}
