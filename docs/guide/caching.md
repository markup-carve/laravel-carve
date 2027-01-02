# Caching

Set cache.enabled to true to use a Laravel cache store. cache.store, cache.ttl, and cache.prefix select the store and entry policy. A profile's options, the id prefix of the call and the engine pin separate cached outputs. File rendering checks the content hashes of included dependencies before reusing an entry. A profile with a custom include resolver or a social resolver is not cached, because its answers can change. Changing an option or registering a writer disables caching on that adapter instance.

See the [migration guide](migration.md#cache-and-result-data).
