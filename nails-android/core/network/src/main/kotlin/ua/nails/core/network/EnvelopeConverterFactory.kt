package ua.nails.core.network

import java.lang.reflect.Type
import kotlinx.serialization.KSerializer
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.serializer
import okhttp3.RequestBody
import okhttp3.ResponseBody
import retrofit2.Converter
import retrofit2.Retrofit

/**
 * kotlinx.serialization converter that also accepts Laravel `JsonResource` wrapping.
 *
 * A single resource may come as `{...}` or as `{"data": {...}}`. The wrapper is removed only when
 * `data` is an object and the target type has no `data` property itself, so cursor pages
 * (`{"data": [...], "meta": ...}`) are decoded as they are.
 */
internal class EnvelopeConverterFactory(
    private val json: Json,
    private val requestDelegate: Converter.Factory,
) : Converter.Factory() {

    override fun responseBodyConverter(
        type: Type,
        annotations: Array<out Annotation>,
        retrofit: Retrofit,
    ): Converter<ResponseBody, *>? {
        if (type == Unit::class.java) return null
        @Suppress("UNCHECKED_CAST")
        val serializer = json.serializersModule.serializer(type) as KSerializer<Any?>
        val targetHasDataField = (0 until serializer.descriptor.elementsCount)
            .any { serializer.descriptor.getElementName(it) == "data" }
        return Converter<ResponseBody, Any?> { body ->
            body.use {
                val element = json.parseToJsonElement(it.string())
                json.decodeFromJsonElement(serializer, if (targetHasDataField) element else element.unwrapData())
            }
        }
    }

    override fun requestBodyConverter(
        type: Type,
        parameterAnnotations: Array<out Annotation>,
        methodAnnotations: Array<out Annotation>,
        retrofit: Retrofit,
    ): Converter<*, RequestBody>? =
        requestDelegate.requestBodyConverter(type, parameterAnnotations, methodAnnotations, retrofit)

    private fun JsonElement.unwrapData(): JsonElement {
        val data = (this as? JsonObject)?.get("data")
        return if (data is JsonObject) data else this
    }
}
