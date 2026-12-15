/*
 * PHP FFI declarations for the Merman native C ABI 4.
 *
 * Derived from the generated `include/merman.h` shipped with the Merman native SDK
 * (https://github.com/Latias94/merman, crates/merman-ffi). PHP's FFI parser does not run the C
 * preprocessor, so macros, enums and `noexcept` annotations are omitted; their values live in the
 * PHP enums and constants of this package.
 *
 * Keep this file in sync with the header of the SDK release the package targets.
 */

typedef int32_t MermanNativeStatus;
typedef int32_t MermanNativeOperationCode;
typedef uint64_t MermanNativeEngineToken;
typedef uint64_t MermanNativeOperationControlToken;

typedef struct MermanNativeSlice MermanNativeSlice;
typedef struct MermanNativeBuffer MermanNativeBuffer;
typedef struct MermanNativeTextMeasureRequest MermanNativeTextMeasureRequest;
typedef struct MermanNativeTextMeasureResult MermanNativeTextMeasureResult;
typedef struct MermanNativeEngineConfig MermanNativeEngineConfig;
typedef struct MermanNativeOperationRequest MermanNativeOperationRequest;
typedef struct MermanNativeResult MermanNativeResult;
typedef struct MermanNativeApiRequest MermanNativeApiRequest;
typedef struct MermanNativeApi MermanNativeApi;
typedef struct MermanNativeIconPack MermanNativeIconPack;
typedef struct MermanNativeEngineServicesConfig MermanNativeEngineServicesConfig;
typedef struct MermanNativeFontEngineConfig MermanNativeFontEngineConfig;

typedef MermanNativeStatus (*MermanNativeTextMeasureCallback)(const MermanNativeTextMeasureRequest *request, MermanNativeTextMeasureResult *out_result, void *user_data);

typedef MermanNativeStatus (*MermanNativeRuntimeCatalogFn)(MermanNativeResult *out_result);
typedef MermanNativeStatus (*MermanNativeEngineNewFn)(const MermanNativeEngineConfig *config, MermanNativeEngineToken *out_engine, MermanNativeResult *out_result);
typedef MermanNativeStatus (*MermanNativeEngineTryCloseFn)(MermanNativeEngineToken engine);
typedef MermanNativeStatus (*MermanNativeExecuteCollectFn)(MermanNativeEngineToken engine, const MermanNativeOperationRequest *request, MermanNativeResult *out_result);
typedef void (*MermanNativeResultFreeFn)(MermanNativeResult *result);
typedef MermanNativeStatus (*MermanNativeMetadataCollectFn)(MermanNativeSlice metadata_id, MermanNativeResult *out_result);
typedef MermanNativeStatus (*MermanNativeEngineNewWithServicesFn)(const MermanNativeEngineServicesConfig *config, MermanNativeEngineToken *out_engine, MermanNativeResult *out_result);
typedef MermanNativeStatus (*MermanNativeOperationControlNewFn)(uint64_t timeout_ms, uint8_t has_timeout_ms, MermanNativeOperationControlToken *out_control, MermanNativeResult *out_result);
typedef MermanNativeStatus (*MermanNativeOperationControlCancelFn)(MermanNativeOperationControlToken control);
typedef MermanNativeStatus (*MermanNativeOperationControlReleaseFn)(MermanNativeOperationControlToken control);
typedef MermanNativeStatus (*MermanNativeExecuteCollectControlledFn)(MermanNativeEngineToken engine, MermanNativeOperationControlToken control, const MermanNativeOperationRequest *request, MermanNativeResult *out_result);
typedef MermanNativeStatus (*MermanNativeEngineNewWithFontsFn)(const MermanNativeFontEngineConfig *config, MermanNativeEngineToken *out_engine, MermanNativeResult *out_result);

struct MermanNativeSlice {
    uint32_t struct_size;
    const uint8_t *data;
    size_t len;
};

struct MermanNativeBuffer {
    uint32_t struct_size;
    uint8_t *data;
    size_t len;
};

struct MermanNativeTextMeasureRequest {
    uint32_t struct_size;
    uint32_t text_measurement_protocol_version;
    MermanNativeSlice text;
    MermanNativeSlice font_family;
    double font_size;
    MermanNativeSlice font_weight;
    MermanNativeSlice font_style;
    double max_width;
    double line_height;
    double letter_spacing;
    double word_spacing;
    int32_t wrap_mode;
    int32_t direction;
    int32_t white_space;
    uint8_t has_max_width;
    int32_t phase;
    int32_t operation;
};

struct MermanNativeTextMeasureResult {
    uint32_t struct_size;
    uint8_t handled;
    uint8_t has_raw_width;
    int32_t result_kind;
    double width;
    double height;
    double length;
    double bbox_left;
    double bbox_right;
    double raw_width;
    size_t line_count;
};

struct MermanNativeEngineConfig {
    uint32_t struct_size;
    MermanNativeSlice options_json;
    MermanNativeTextMeasureCallback text_measure;
    void *text_measure_user_data;
};

struct MermanNativeOperationRequest {
    uint32_t struct_size;
    MermanNativeOperationCode operation;
    MermanNativeSlice source;
    MermanNativeSlice uri;
    MermanNativeSlice options_json;
};

struct MermanNativeResult {
    uint32_t struct_size;
    uint64_t allocation_token;
    MermanNativeStatus status;
    MermanNativeOperationCode operation;
    MermanNativeSlice media_type;
    MermanNativeBuffer data;
    MermanNativeBuffer metadata_or_error_json;
};

struct MermanNativeApiRequest {
    uint32_t struct_size;
    uint32_t expected_abi_version;
    MermanNativeSlice expected_minimum_prefix_layout_digest;
};

struct MermanNativeApi {
    uint32_t struct_size;
    uint32_t abi_version;
    MermanNativeSlice minimum_prefix_layout_digest;
    MermanNativeSlice full_descriptor_digest;
    MermanNativeSlice capability_catalog_digest;
    MermanNativeSlice package_version;
    MermanNativeRuntimeCatalogFn runtime_catalog;
    MermanNativeEngineNewFn engine_new;
    MermanNativeEngineTryCloseFn engine_try_close;
    MermanNativeExecuteCollectFn execute_collect;
    MermanNativeResultFreeFn result_free;
    MermanNativeMetadataCollectFn metadata_collect;
    MermanNativeEngineNewWithServicesFn engine_new_with_services;
    MermanNativeOperationControlNewFn operation_control_new;
    MermanNativeOperationControlCancelFn operation_control_cancel;
    MermanNativeOperationControlReleaseFn operation_control_release;
    MermanNativeExecuteCollectControlledFn execute_collect_controlled;
    MermanNativeEngineNewWithFontsFn engine_new_with_fonts;
};

struct MermanNativeIconPack {
    uint32_t struct_size;
    MermanNativeSlice json;
    MermanNativeSlice registration_name;
};

struct MermanNativeEngineServicesConfig {
    uint32_t struct_size;
    MermanNativeEngineConfig engine_config;
    const MermanNativeIconPack *icon_packs;
    size_t icon_pack_count;
};

struct MermanNativeFontEngineConfig {
    uint32_t struct_size;
    MermanNativeSlice options_json;
    const MermanNativeSlice *fonts;
    size_t font_count;
    uint8_t use_bundled_fonts;
};

MermanNativeStatus merman_get_native_api(const MermanNativeApiRequest *request, MermanNativeApi *out_api);
