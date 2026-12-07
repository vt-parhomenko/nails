package ua.nails.core.network

/**
 * Build-time network settings provided by `:app`.
 *
 * @property baseUrl API origin ending with "/", e.g. `https://api.example.ua/` (architecture 7.2).
 * @property appVersionCode sent as `X-App-Version`; the server answers 426 to builds older than its minimum.
 */
data class NetworkConfig(
    val baseUrl: String,
    val appVersionCode: Int,
) {
    init {
        require(baseUrl.endsWith("/")) { "baseUrl must end with '/': $baseUrl" }
    }
}
