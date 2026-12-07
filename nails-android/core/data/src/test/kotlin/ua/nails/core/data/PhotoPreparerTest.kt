package ua.nails.core.data

import org.junit.Assert.assertEquals
import org.junit.Test

class PhotoPreparerTest {
    @Test
    fun aBigPhotoIsScaledDownToTheLongestSideAndASmallOneStaysAsItIs() {
        assertEquals(2560 to 1920, PhotoPreparer.targetSize(4000, 3000))
        assertEquals("portrait", 1440 to 2560, PhotoPreparer.targetSize(3024, 5376))
        assertEquals(1600 to 1200, PhotoPreparer.targetSize(1600, 1200))
        assertEquals(2560 to 2560, PhotoPreparer.targetSize(2560, 2560))
        assertEquals("a long strip keeps at least a pixel", 2560 to 1, PhotoPreparer.targetSize(60000, 10))
    }
}
