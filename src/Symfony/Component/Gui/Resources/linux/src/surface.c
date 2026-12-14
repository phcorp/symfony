#include "surface.h"

#include <gdk/gdk.h>
#include <math.h>
#include <pango/pangocairo.h>
#include <string.h>

#define MAX_LAYOUTS 4000
#define MAX_WIDTHS 50000
#define MAX_SHADOWS 64
#define MAX_TILES 65536

struct GuiSurfaces {
    char *system;
    PangoContext *context;
    GHashTable *images;  /* id -> Image */
    GHashTable *widths;  /* font and text -> double */
    GHashTable *layouts; /* font, spacing and text -> PangoLayout */
    GHashTable *shadows; /* shape -> cairo_surface_t, A8 */
};

typedef struct {
    GBytes *bytes;
    gboolean svg;
    cairo_surface_t *surface; /* decoded when first drawn; an SVG, at the size it was last drawn */
    int width, height;
    gboolean failed;
} Image;

static void image_free(gpointer data)
{
    Image *image = data;
    g_bytes_unref(image->bytes);
    g_clear_pointer(&image->surface, cairo_surface_destroy);
    g_free(image);
}

GuiSurfaces *gui_surfaces_new(const char *system)
{
    GuiSurfaces *surfaces = g_new0(GuiSurfaces, 1);
    cairo_font_options_t *options = cairo_font_options_create();

    surfaces->system = g_strdup(NULL != system && '\0' != *system ? system : "Sans");
    surfaces->context = pango_font_map_create_context(pango_cairo_font_map_get_default());
    /* Advances as the font has them, at any scale: a word is as wide alone, in a line and once turned */
    cairo_font_options_set_hint_metrics(options, CAIRO_HINT_METRICS_OFF);
    cairo_font_options_set_hint_style(options, CAIRO_HINT_STYLE_NONE);
    cairo_font_options_set_antialias(options, CAIRO_ANTIALIAS_GRAY);
    pango_cairo_context_set_font_options(surfaces->context, options);
    pango_context_set_round_glyph_positions(surfaces->context, FALSE);
    cairo_font_options_destroy(options);
    surfaces->images = g_hash_table_new_full(g_str_hash, g_str_equal, g_free, image_free);
    surfaces->widths = g_hash_table_new_full(g_str_hash, g_str_equal, g_free, g_free);
    surfaces->layouts = g_hash_table_new_full(g_str_hash, g_str_equal, g_free, g_object_unref);
    surfaces->shadows = g_hash_table_new_full(g_str_hash, g_str_equal, g_free, (GDestroyNotify) cairo_surface_destroy);
    return surfaces;
}

void gui_surfaces_free(GuiSurfaces *surfaces)
{
    if (NULL == surfaces) {
        return;
    }
    g_hash_table_unref(surfaces->images);
    g_hash_table_unref(surfaces->widths);
    g_hash_table_unref(surfaces->layouts);
    g_hash_table_unref(surfaces->shadows);
    g_object_unref(surfaces->context);
    g_free(surfaces->system);
    g_free(surfaces);
}

/* ---- JSON ---- */

/* An operation that does not follow the contract is not drawn, never read past its end */
static gboolean numbers(JsonObject *op, const char *name, double *out, guint count)
{
    JsonNode *node = json_object_get_member(op, name);
    if (NULL == node || !JSON_NODE_HOLDS_ARRAY(node) || count != json_array_get_length(json_node_get_array(node))) {
        return FALSE;
    }
    for (guint i = 0; i < count; i++) {
        JsonNode *value = json_array_get_element(json_node_get_array(node), i);
        if (!JSON_NODE_HOLDS_VALUE(value)) {
            return FALSE;
        }
        out[i] = json_node_get_double(value);
        if (!isfinite(out[i])) {
            return FALSE;
        }
    }
    return TRUE;
}

static gboolean box_of(JsonObject *op, const char *name, double out[4])
{
    if (!numbers(op, name, out, 4)) {
        return FALSE;
    }
    out[2] = MAX(0, out[2]);
    out[3] = MAX(0, out[3]);
    return TRUE;
}

static gboolean color_from(JsonArray *array, double out[4])
{
    if (NULL == array || 4 != json_array_get_length(array)) {
        return FALSE;
    }
    for (guint i = 0; i < 4; i++) {
        out[i] = json_array_get_double_element(array, i) / (i < 3 ? 255 : 1);
    }
    return TRUE;
}

static JsonArray *array_of(JsonObject *op, const char *name)
{
    JsonNode *node = json_object_get_member(op, name);
    return NULL != node && JSON_NODE_HOLDS_ARRAY(node) ? json_node_get_array(node) : NULL;
}

static const char *string_of(JsonObject *op, const char *name)
{
    JsonNode *node = json_object_get_member(op, name);
    return NULL != node && JSON_NODE_HOLDS_VALUE(node) ? json_node_get_string(node) : NULL;
}

static double number_of(JsonObject *op, const char *name, double fallback)
{
    JsonNode *node = json_object_get_member(op, name);
    return NULL != node && JSON_NODE_HOLDS_VALUE(node) ? json_node_get_double(node) : fallback;
}

static gboolean flag_of(JsonObject *op, const char *name)
{
    JsonNode *node = json_object_get_member(op, name);
    return NULL != node && JSON_NODE_HOLDS_VALUE(node) && json_node_get_boolean(node);
}

static gboolean source_color(cairo_t *cr, JsonObject *op)
{
    double c[4];
    if (!color_from(array_of(op, "color"), c)) {
        return FALSE;
    }
    cairo_set_source_rgba(cr, c[0], c[1], c[2], c[3]);
    return TRUE;
}

/* ---- Fonts ---- */

static char *families(GuiSurfaces *surfaces, JsonObject *font)
{
    JsonArray *family = NULL != font ? array_of(font, "family") : NULL;
    GString *out = g_string_new(NULL);
    for (guint i = 0; NULL != family && i < json_array_get_length(family); i++) {
        const char *name = json_array_get_string_element(family, i);
        if (NULL == name || NULL != strpbrk(name, ",;{}\"\\\n")) {
            continue;
        }
        if (0 == g_ascii_strcasecmp(name, "system-ui") || 0 == g_ascii_strcasecmp(name, "-apple-system") || 0 == g_ascii_strcasecmp(name, "blinkmacsystemfont")
            || 0 == g_ascii_strcasecmp(name, "ui-sans-serif")) {
            name = surfaces->system;
        } else if (0 == g_ascii_strcasecmp(name, "ui-serif")) {
            name = "serif";
        } else if (0 == g_ascii_strcasecmp(name, "ui-monospace")) {
            name = "monospace";
        }
        g_string_append_printf(out, "%s%s", out->len > 0 ? "," : "", name);
    }
    if (0 == out->len) {
        g_string_append(out, "serif");
    }
    return g_string_free(out, FALSE);
}

static PangoFontDescription *description(GuiSurfaces *surfaces, JsonObject *font)
{
    PangoFontDescription *out = pango_font_description_new();
    g_autofree char *family = families(surfaces, font);
    double size = CLAMP(NULL != font ? number_of(font, "size", 16) : 16, 1, 2000);
    double weight = CLAMP(NULL != font ? number_of(font, "weight", 400) : 400, 1, 1000);
    pango_font_description_set_family(out, family);
    pango_font_description_set_absolute_size(out, size * PANGO_SCALE);
    pango_font_description_set_weight(out, (PangoWeight) round(weight));
    if (NULL != font && flag_of(font, "italic")) {
        pango_font_description_set_style(out, PANGO_STYLE_ITALIC);
    }
    if (NULL != font && flag_of(font, "smallCaps")) {
        pango_font_description_set_variant(out, PANGO_VARIANT_SMALL_CAPS);
    }
    return out;
}

char *gui_surfaces_font_css(GuiSurfaces *surfaces, JsonObject *font)
{
    g_autofree char *family = families(surfaces, font);
    g_auto(GStrv) names = g_strsplit(family, ",", -1);
    g_autofree char *quoted = g_strjoinv("\", \"", names);
    char size[G_ASCII_DTOSTR_BUF_SIZE];
    g_ascii_formatd(size, sizeof size, "%.3f", number_of(font, "size", 16));
    return g_strdup_printf("font-family: \"%s\"; font-size: %spx; font-weight: %d; font-style: %s;", quoted, size, (int) CLAMP(number_of(font, "weight", 400), 1, 1000),
        flag_of(font, "italic") ? "italic" : "normal");
}

/* A text in a font, as one line; letter spacing is put by the caller, see draw_text() */
static PangoLayout *shape(GuiSurfaces *surfaces, const PangoFontDescription *font, const char *text)
{
    PangoLayout *layout = pango_layout_new(surfaces->context);
    pango_layout_set_single_paragraph_mode(layout, TRUE);
    pango_layout_set_font_description(layout, font);
    pango_layout_set_text(layout, text, -1);
    return layout;
}

static double layout_width(PangoLayout *layout)
{
    PangoRectangle logical;
    pango_layout_get_extents(layout, NULL, &logical);
    return (double) logical.width / PANGO_SCALE;
}

static double width_of(GuiSurfaces *surfaces, const PangoFontDescription *font, const char *name, const char *text)
{
    g_autofree char *key = g_strdup_printf("%s\x1f%s", name, text);
    double *known = g_hash_table_lookup(surfaces->widths, key);
    if (NULL != known) {
        return *known;
    }
    if (g_hash_table_size(surfaces->widths) > MAX_WIDTHS) {
        g_hash_table_remove_all(surfaces->widths);
    }
    g_autoptr(PangoLayout) layout = shape(surfaces, font, text);
    known = g_new(double, 1);
    *known = layout_width(layout);
    g_hash_table_insert(surfaces->widths, g_steal_pointer(&key), known);
    return *known;
}

double gui_surfaces_width(GuiSurfaces *surfaces, JsonObject *font, const char *text)
{
    g_autoptr(PangoFontDescription) described = description(surfaces, font);
    g_autofree char *name = pango_font_description_to_string(described);
    return width_of(surfaces, described, name, text);
}

void gui_surfaces_metrics(GuiSurfaces *surfaces, JsonObject *font, double out[4])
{
    g_autoptr(PangoFontDescription) described = description(surfaces, font);
    PangoFontMetrics *metrics = pango_context_get_metrics(surfaces->context, described, NULL);
    g_autoptr(PangoLayout) capital = shape(surfaces, described, "H");
    PangoRectangle ink;
    out[0] = (double) pango_font_metrics_get_ascent(metrics) / PANGO_SCALE;
    out[1] = (double) pango_font_metrics_get_descent(metrics) / PANGO_SCALE;
    out[2] = MAX(0, (double) pango_font_metrics_get_height(metrics) / PANGO_SCALE - out[0] - out[1]);
    pango_layout_line_get_extents(pango_layout_get_line_readonly(capital, 0), &ink, NULL);
    out[3] = MAX(0, -(double) ink.y / PANGO_SCALE);
    pango_font_metrics_unref(metrics);
}

static void draw_layout(GuiSurfaces *surfaces, cairo_t *cr, const PangoFontDescription *font, const char *name, const char *text, double x, double y)
{
    g_autofree char *key = g_strdup_printf("%s\x1f%s", name, text);
    PangoLayout *layout = g_hash_table_lookup(surfaces->layouts, key);
    if (NULL == layout) {
        if (g_hash_table_size(surfaces->layouts) > MAX_LAYOUTS) {
            g_hash_table_remove_all(surfaces->layouts);
        }
        layout = shape(surfaces, font, text);
        g_hash_table_insert(surfaces->layouts, g_steal_pointer(&key), layout);
    }
    cairo_move_to(cr, x, y);
    pango_cairo_show_layout_line(cr, pango_layout_get_line_readonly(layout, 0));
}

static void draw_text(GuiSurfaces *surfaces, cairo_t *cr, JsonObject *op)
{
    const char *text = string_of(op, "text");
    JsonNode *font_node = json_object_get_member(op, "font");
    if (NULL == text || NULL == font_node || !JSON_NODE_HOLDS_OBJECT(font_node) || !source_color(cr, op)) {
        return;
    }
    g_autoptr(PangoFontDescription) font = description(surfaces, json_node_get_object(font_node));
    g_autofree char *name = pango_font_description_to_string(font);
    double x = number_of(op, "x", 0);
    double y = number_of(op, "y", 0);
    double letter = number_of(op, "letterSpacing", 0);
    double space = width_of(surfaces, font, name, " ") + letter + number_of(op, "wordSpacing", 0);
    g_auto(GStrv) words = g_strsplit(text, " ", -1);
    int count = (int) g_strv_length(words);
    gboolean rtl = flag_of(op, "rtl");

    /* Each word where the widths of those before put it, as they were measured; from the right, the first word is last */
    for (int i = 0; i < count; i++) {
        const char *word = words[rtl ? count - 1 - i : i];
        if ('\0' != *word) {
            double width = width_of(surfaces, font, name, word);
            if (0 == letter) {
                draw_layout(surfaces, cr, font, name, word, x, y);
                x += width;
            } else {
                /* Spaced letters are drawn one by one, each where the text before it ends: kerning stays */
                glong length = g_utf8_strlen(word, -1);
                double start = x;
                glong at = 0;
                for (const char *c = word; '\0' != *c;) {
                    const char *next = g_utf8_next_char(c);
                    while ('\0' != *next && (g_unichar_ismark(g_utf8_get_char(next)) || g_unichar_iszerowidth(g_utf8_get_char(next)))) {
                        next = g_utf8_next_char(next);
                    }
                    g_autofree char *cluster = g_strndup(c, (gsize) (next - c));
                    g_autofree char *before = g_strndup(word, (gsize) (next - word));
                    double own = width_of(surfaces, font, name, cluster);
                    double end = width_of(surfaces, font, name, before);
                    draw_layout(surfaces, cr, font, name, cluster, rtl ? start + width - end + letter * (double) (length - at - 1) : start + end - own + letter * (double) at, y);
                    at += g_utf8_strlen(c, next - c);
                    c = next;
                }
                x += width + letter * (double) length;
            }
        }
        x += space;
    }
}

/* ---- Images ---- */

gboolean gui_surfaces_svg(void)
{
    static int known = -1;
    if (known < 0) {
        GSList *formats = gdk_pixbuf_get_formats();
        known = 0;
        for (GSList *f = formats; NULL != f; f = f->next) {
            g_autofree char *name = gdk_pixbuf_format_get_name(f->data);
            known = known || 0 == strcmp(name, "svg");
        }
        g_slist_free(formats);
    }
    return 1 == known;
}

void gui_surfaces_resource(GuiSurfaces *surfaces, const char *id, const char *mime, const char *data)
{
    if (NULL == data) {
        g_hash_table_remove(surfaces->images, id);
        return;
    }
    gsize length = 0;
    guchar *bytes = g_base64_decode(data, &length);
    Image *image = g_new0(Image, 1);
    image->bytes = g_bytes_new_take(bytes, length);
    image->svg = NULL != mime && g_str_has_prefix(mime, "image/svg");
    g_hash_table_replace(surfaces->images, g_strdup(id), image);
}

/* Decoded: `width` and `height`, in device pixels, matter to an SVG only */
static Image *image_at(GuiSurfaces *surfaces, const char *id, double width, double height)
{
    Image *image = NULL != id ? g_hash_table_lookup(surfaces->images, id) : NULL;
    int w = (int) CLAMP(ceil(width), 1, 8192);
    int h = (int) CLAMP(ceil(height), 1, 8192);
    if (NULL == image || image->failed) {
        return NULL;
    }
    if (NULL != image->surface && (!image->svg || (w == image->width && h == image->height))) {
        return image;
    }
    g_autoptr(GInputStream) stream = g_memory_input_stream_new_from_bytes(image->bytes);
    g_autoptr(GError) error = NULL;
    g_autoptr(GdkPixbuf) pixbuf = image->svg ? gdk_pixbuf_new_from_stream_at_scale(stream, w, h, FALSE, NULL, &error) : gdk_pixbuf_new_from_stream(stream, NULL, &error);
    if (NULL == pixbuf) {
        g_message("image %s: %s", id, error->message);
        image->failed = TRUE;
        return NULL;
    }
    g_clear_pointer(&image->surface, cairo_surface_destroy);
    image->width = gdk_pixbuf_get_width(pixbuf);
    image->height = gdk_pixbuf_get_height(pixbuf);
    image->surface = cairo_image_surface_create(CAIRO_FORMAT_ARGB32, image->width, image->height);
    /* Premultiplied by hand: GDK's function for it goes in later versions of GTK */
    guchar *out = cairo_image_surface_get_data(image->surface);
    int stride = cairo_image_surface_get_stride(image->surface);
    const guchar *in = gdk_pixbuf_read_pixels(pixbuf);
    int channels = gdk_pixbuf_get_n_channels(pixbuf);
    int row = gdk_pixbuf_get_rowstride(pixbuf);
    cairo_surface_flush(image->surface);
    for (int y = 0; NULL != out && y < image->height; y++) {
        guint32 *line = (guint32 *) (void *) (out + (gsize) y * (gsize) stride);
        for (int x = 0; x < image->width; x++) {
            const guchar *p = in + (gsize) y * (gsize) row + (gsize) x * (gsize) channels;
            guint32 a = 4 == channels ? p[3] : 255;
            line[x] = a << 24 | ((p[0] * a + 127) / 255) << 16 | ((p[1] * a + 127) / 255) << 8 | (p[2] * a + 127) / 255;
        }
    }
    cairo_surface_mark_dirty(image->surface);
    return image;
}

static void paint_image(cairo_t *cr, Image *image, const double box[4], gboolean pixelated)
{
    if (box[2] <= 0 || box[3] <= 0) {
        return;
    }
    cairo_save(cr);
    cairo_rectangle(cr, box[0], box[1], box[2], box[3]);
    cairo_clip(cr);
    cairo_translate(cr, box[0], box[1]);
    cairo_scale(cr, box[2] / image->width, box[3] / image->height);
    cairo_set_source_surface(cr, image->surface, 0, 0);
    /* Its edges are its own, not mixed with nothing past them */
    cairo_pattern_set_extend(cairo_get_source(cr), CAIRO_EXTEND_PAD);
    cairo_pattern_set_filter(cairo_get_source(cr), pixelated ? CAIRO_FILTER_NEAREST : CAIRO_FILTER_GOOD);
    cairo_paint(cr);
    cairo_restore(cr);
}

static void draw_tiles(GuiSurfaces *surfaces, cairo_t *cr, JsonObject *op, double scale)
{
    double box[4], tile[4], step[2], count[2];
    if (!box_of(op, "rect", box) || !box_of(op, "tile", tile) || !numbers(op, "step", step, 2) || !numbers(op, "count", count, 2) || tile[2] <= 0 || tile[3] <= 0) {
        return;
    }
    Image *image = image_at(surfaces, string_of(op, "image"), tile[2] * scale, tile[3] * scale);
    if (NULL == image) {
        return;
    }
    gboolean pixelated = flag_of(op, "pixelated");
    cairo_save(cr);
    cairo_rectangle(cr, box[0], box[1], box[2], box[3]);
    cairo_clip(cr);
    if (count[0] * count[1] > 64 && fabs(step[0] - tile[2]) < 0.01 && fabs(step[1] - tile[3]) < 0.01) {
        cairo_translate(cr, tile[0], tile[1]);
        cairo_scale(cr, tile[2] / image->width, tile[3] / image->height);
        cairo_set_source_surface(cr, image->surface, 0, 0);
        cairo_pattern_set_extend(cairo_get_source(cr), CAIRO_EXTEND_REPEAT);
        cairo_pattern_set_filter(cairo_get_source(cr), pixelated ? CAIRO_FILTER_NEAREST : CAIRO_FILTER_GOOD);
        cairo_paint(cr);
    } else if (count[0] * count[1] <= MAX_TILES) {
        for (int row = 0; row < count[1]; row++) {
            for (int column = 0; column < count[0]; column++) {
                double at[4] = {tile[0] + column * step[0], tile[1] + row * step[1], tile[2], tile[3]};
                paint_image(cr, image, at, pixelated);
            }
        }
    }
    cairo_restore(cr);
}

/* ---- Shapes ---- */

/* A box with rounded corners: the x and the y radius of the top left, top right, bottom right and bottom left ones */
static void add_box(cairo_t *cr, const double b[4], const double *r)
{
    const double k = 1 - 0.55228475;
    if (NULL == r) {
        cairo_rectangle(cr, b[0], b[1], b[2], b[3]);
        return;
    }
    double right = b[0] + b[2];
    double bottom = b[1] + b[3];
    cairo_new_sub_path(cr);
    cairo_move_to(cr, b[0] + r[0], b[1]);
    cairo_line_to(cr, right - r[2], b[1]);
    cairo_curve_to(cr, right - r[2] * k, b[1], right, b[1] + r[3] * k, right, b[1] + r[3]);
    cairo_line_to(cr, right, bottom - r[5]);
    cairo_curve_to(cr, right, bottom - r[5] * k, right - r[4] * k, bottom, right - r[4], bottom);
    cairo_line_to(cr, b[0] + r[6], bottom);
    cairo_curve_to(cr, b[0] + r[6] * k, bottom, b[0], bottom - r[7] * k, b[0], bottom - r[7]);
    cairo_line_to(cr, b[0], b[1] + r[1]);
    cairo_curve_to(cr, b[0], b[1] + r[1] * k, b[0] + r[0] * k, b[1], b[0] + r[0], b[1]);
    cairo_close_path(cr);
}

static void add_points(cairo_t *cr, JsonArray *points)
{
    for (guint i = 0; NULL != points && i + 1 < json_array_get_length(points); i += 2) {
        cairo_line_to(cr, json_array_get_double_element(points, i), json_array_get_double_element(points, i + 1));
    }
}

static void draw_gradient(cairo_t *cr, JsonObject *op)
{
    double box[4], line[4], ellipse[4];
    JsonArray *stops = array_of(op, "stops");
    cairo_pattern_t *pattern = NULL;
    if (!box_of(op, "rect", box) || NULL == stops) {
        return;
    }
    if (numbers(op, "line", line, 4)) {
        pattern = cairo_pattern_create_linear(line[0], line[1], line[2], line[3]);
    } else if (numbers(op, "ellipse", ellipse, 4) && ellipse[2] > 0 && ellipse[3] > 0) {
        cairo_matrix_t matrix;
        pattern = cairo_pattern_create_radial(0, 0, 0, 0, 0, 1);
        cairo_matrix_init_scale(&matrix, 1 / ellipse[2], 1 / ellipse[3]);
        cairo_matrix_translate(&matrix, -ellipse[0], -ellipse[1]);
        cairo_pattern_set_matrix(pattern, &matrix);
    } else {
        return;
    }
    cairo_pattern_set_extend(pattern, CAIRO_EXTEND_PAD);
    for (guint i = 0; i < json_array_get_length(stops); i++) {
        JsonNode *node = json_array_get_element(stops, i);
        JsonArray *stop = JSON_NODE_HOLDS_ARRAY(node) ? json_node_get_array(node) : NULL;
        double c[4];
        if (NULL != stop && 2 == json_array_get_length(stop) && JSON_NODE_HOLDS_ARRAY(json_array_get_element(stop, 1)) && color_from(json_array_get_array_element(stop, 1), c)) {
            cairo_pattern_add_color_stop_rgba(pattern, json_array_get_double_element(stop, 0), c[0], c[1], c[2], c[3]);
        }
    }
    cairo_rectangle(cr, box[0], box[1], box[2], box[3]);
    cairo_set_source(cr, pattern);
    cairo_fill(cr);
    cairo_pattern_destroy(pattern);
}

/* Three box blurs are a Gaussian one to the eye; `sigma` in pixels */
static void blur_line(const guint8 *in, guint8 *out, int length, int step, int radius)
{
    int size = 2 * radius + 1;
    int sum = 0;
    for (int i = -radius; i <= radius; i++) {
        sum += in[CLAMP(i, 0, length - 1) * step];
    }
    for (int i = 0; i < length; i++) {
        out[i * step] = (guint8) ((sum + radius) / size);
        sum += in[MIN(i + radius + 1, length - 1) * step] - in[MAX(i - radius, 0) * step];
    }
}

static void blur(cairo_surface_t *surface, double sigma)
{
    int width = cairo_image_surface_get_width(surface);
    int height = cairo_image_surface_get_height(surface);
    int stride = cairo_image_surface_get_stride(surface);
    guint8 *data = cairo_image_surface_get_data(surface);
    int radius = (int) round((sqrt(4 * sigma * sigma + 1) - 1) / 2);
    if (radius < 1 || NULL == data) {
        return;
    }
    cairo_surface_flush(surface);
    g_autofree guint8 *other = g_malloc((gsize) stride * (gsize) height);
    for (int pass = 0; pass < 3; pass++) {
        for (int y = 0; y < height; y++) {
            blur_line(data + (gsize) y * (gsize) stride, other + (gsize) y * (gsize) stride, width, 1, radius);
        }
        for (int x = 0; x < width; x++) {
            blur_line(other + x, data + x, height, stride, radius);
        }
    }
    cairo_surface_mark_dirty(surface);
}

/* Outside `hole`, or with `inset`, inside it */
static void draw_shadow(GuiSurfaces *surfaces, cairo_t *cr, JsonObject *op, double scale)
{
    double box[4], hole[4], radii[8], hole_radii[8];
    if (!box_of(op, "rect", box) || !box_of(op, "hole", hole)) {
        return;
    }
    gboolean round_box = numbers(op, "radii", radii, 8);
    gboolean round_hole = numbers(op, "holeRadii", hole_radii, 8);
    gboolean inset = flag_of(op, "inset");
    double amount = MAX(0, number_of(op, "blur", 0));
    double reach = amount * 1.5 + 1;
    double outer[4] = {box[0] - reach, box[1] - reach, box[2] + 2 * reach, box[3] + 2 * reach};
    if (inset) {
        memcpy(outer, hole, sizeof outer);
    }
    /* Blurred past its edges too: what is there matters to what is inside them */
    double around = inset ? ceil(reach * scale) : 0;
    double wide_px = ceil(outer[2] * scale);
    double high_px = ceil(outer[3] * scale);
    /* Of a size a screen shows, checked before it is a whole number: the application sends the part in sight */
    if (!(wide_px >= 1 && high_px >= 1 && (wide_px + 2 * around) * (high_px + 2 * around) <= 64e6 && wide_px + 2 * around <= 32000 && high_px + 2 * around <= 32000 && amount * scale <= 4000)) {
        return;
    }
    int width = (int) wide_px;
    int height = (int) high_px;
    cairo_save(cr);
    add_box(cr, hole, round_hole ? hole_radii : NULL);
    if (!inset) {
        double left = MIN(outer[0], hole[0]) - 1;
        double top = MIN(outer[1], hole[1]) - 1;
        cairo_rectangle(cr, left, top, MAX(outer[0] + outer[2], hole[0] + hole[2]) + 1 - left, MAX(outer[1] + outer[3], hole[1] + hole[3]) + 1 - top);
        cairo_set_fill_rule(cr, CAIRO_FILL_RULE_EVEN_ODD);
    }
    cairo_clip(cr);

    GString *key = g_string_new(inset ? "i" : "o");
    double shape_of[] = {box[0] - outer[0], box[1] - outer[1], box[2], box[3], outer[2], outer[3], amount, scale};
    for (guint i = 0; i < G_N_ELEMENTS(shape_of); i++) {
        g_string_append_printf(key, " %.3f", shape_of[i]);
    }
    for (guint i = 0; round_box && i < 8; i++) {
        g_string_append_printf(key, " %.3f", radii[i]);
    }
    cairo_surface_t *mask = g_hash_table_lookup(surfaces->shadows, key->str);
    if (NULL == mask) {
        int margin = (int) around;
        cairo_surface_t *wide = cairo_image_surface_create(CAIRO_FORMAT_A8, width + 2 * margin, height + 2 * margin);
        cairo_t *draw = cairo_create(wide);
        cairo_translate(draw, margin, margin);
        cairo_scale(draw, scale, scale);
        cairo_translate(draw, -outer[0], -outer[1]);
        if (inset) {
            cairo_paint(draw);
            cairo_set_operator(draw, CAIRO_OPERATOR_CLEAR);
        }
        add_box(draw, box, round_box ? radii : NULL);
        cairo_fill(draw);
        cairo_destroy(draw);
        /* CSS: a Gaussian whose deviation is half the blur */
        blur(wide, amount * scale / 2);
        mask = wide;
        if (margin > 0) {
            mask = cairo_image_surface_create(CAIRO_FORMAT_A8, width, height);
            draw = cairo_create(mask);
            cairo_set_source_surface(draw, wide, -margin, -margin);
            cairo_paint(draw);
            cairo_destroy(draw);
            cairo_surface_destroy(wide);
        }
        if (g_hash_table_size(surfaces->shadows) >= MAX_SHADOWS) {
            g_hash_table_remove_all(surfaces->shadows);
        }
        g_hash_table_insert(surfaces->shadows, g_strdup(key->str), mask);
    }
    g_string_free(key, TRUE);
    if (source_color(cr, op)) {
        cairo_pattern_t *pattern = cairo_pattern_create_for_surface(mask);
        cairo_matrix_t matrix;
        cairo_matrix_init_scale(&matrix, scale, scale);
        cairo_matrix_translate(&matrix, -outer[0], -outer[1]);
        cairo_pattern_set_matrix(pattern, &matrix);
        cairo_mask(cr, pattern);
        cairo_pattern_destroy(pattern);
    }
    cairo_restore(cr);
}

void gui_surfaces_draw(GuiSurfaces *surfaces, cairo_t *cr, JsonArray *ops, double scale)
{
    g_autoptr(GArray) opened = g_array_new(FALSE, FALSE, sizeof(double)); /* what each pop ends: an opacity, or -1 */
    const double none = -1;

    cairo_save(cr);
    for (guint i = 0; NULL != ops && i < json_array_get_length(ops); i++) {
        JsonNode *node = json_array_get_element(ops, i);
        JsonObject *op = JSON_NODE_HOLDS_OBJECT(node) ? json_node_get_object(node) : NULL;
        const char *name = NULL != op ? string_of(op, "o") : NULL;
        double box[4], radii[8];
        if (NULL == name) {
            continue;
        }
        cairo_new_path(cr);
        cairo_set_fill_rule(cr, CAIRO_FILL_RULE_WINDING);
        if (0 == strcmp(name, "fill")) {
            if (box_of(op, "rect", box) && source_color(cr, op)) {
                add_box(cr, box, numbers(op, "radii", radii, 8) ? radii : NULL);
                cairo_fill(cr);
            }
        } else if (0 == strcmp(name, "ring")) {
            double inner[4], inner_radii[8];
            if (box_of(op, "rect", box) && box_of(op, "inner", inner) && source_color(cr, op)) {
                add_box(cr, box, numbers(op, "radii", radii, 8) ? radii : NULL);
                add_box(cr, inner, numbers(op, "innerRadii", inner_radii, 8) ? inner_radii : NULL);
                cairo_set_fill_rule(cr, CAIRO_FILL_RULE_EVEN_ODD);
                cairo_fill(cr);
            }
        } else if (0 == strcmp(name, "poly")) {
            if (source_color(cr, op)) {
                add_points(cr, array_of(op, "points"));
                cairo_close_path(cr);
                cairo_fill(cr);
            }
        } else if (0 == strcmp(name, "stroke")) {
            double dash[2];
            if (source_color(cr, op)) {
                cairo_set_line_width(cr, MAX(0, number_of(op, "width", 1)));
                cairo_set_line_cap(cr, flag_of(op, "round") ? CAIRO_LINE_CAP_ROUND : CAIRO_LINE_CAP_BUTT);
                cairo_set_dash(cr, dash, numbers(op, "dash", dash, 2) && dash[0] >= 0 && dash[1] >= 0 && dash[0] + dash[1] > 0 ? 2 : 0, 0);
                add_points(cr, array_of(op, "points"));
                cairo_stroke(cr);
            }
        } else if (0 == strcmp(name, "text")) {
            draw_text(surfaces, cr, op);
        } else if (0 == strcmp(name, "image")) {
            if (box_of(op, "rect", box)) {
                Image *image = image_at(surfaces, string_of(op, "image"), box[2] * scale, box[3] * scale);
                if (NULL != image) {
                    paint_image(cr, image, box, flag_of(op, "pixelated"));
                }
            }
        } else if (0 == strcmp(name, "tiles")) {
            draw_tiles(surfaces, cr, op, scale);
        } else if (0 == strcmp(name, "gradient")) {
            draw_gradient(cr, op);
        } else if (0 == strcmp(name, "shadow")) {
            draw_shadow(surfaces, cr, op, scale);
        } else if (0 == strcmp(name, "clip")) {
            cairo_save(cr);
            g_array_append_val(opened, none);
            if (box_of(op, "rect", box)) {
                add_box(cr, box, numbers(op, "radii", radii, 8) ? radii : NULL);
            }
            cairo_clip(cr);
        } else if (0 == strcmp(name, "transform")) {
            double m[6];
            cairo_save(cr);
            g_array_append_val(opened, none);
            if (numbers(op, "matrix", m, 6)) {
                cairo_matrix_t matrix = {.xx = m[0], .yx = m[1], .xy = m[2], .yy = m[3], .x0 = m[4], .y0 = m[5]};
                if (fabs(m[0] * m[3] - m[1] * m[2]) < 1e-9) {
                    cairo_rectangle(cr, 0, 0, 0, 0); /* flat: nothing is seen, and cairo takes no such matrix */
                    cairo_clip(cr);
                } else {
                    cairo_transform(cr, &matrix);
                }
            }
        } else if (0 == strcmp(name, "opacity")) {
            double opacity = CLAMP(number_of(op, "opacity", 1), 0, 1);
            cairo_save(cr);
            cairo_push_group(cr);
            g_array_append_val(opened, opacity);
        } else if (0 == strcmp(name, "pop") && opened->len > 0) {
            double opacity = g_array_index(opened, double, opened->len - 1);
            g_array_set_size(opened, opened->len - 1);
            if (opacity >= 0) {
                cairo_pop_group_to_source(cr);
                cairo_paint_with_alpha(cr, opacity);
            }
            cairo_restore(cr);
        }
    }
    while (opened->len > 0) {
        double opacity = g_array_index(opened, double, opened->len - 1);
        g_array_set_size(opened, opened->len - 1);
        if (opacity >= 0) {
            cairo_pop_group_to_source(cr);
            cairo_paint_with_alpha(cr, opacity);
        }
        cairo_restore(cr);
    }
    cairo_restore(cr);
    cairo_new_path(cr);
}

gboolean gui_surface_caret(JsonArray *ops, double box[4])
{
    for (guint i = 0; NULL != ops && i < json_array_get_length(ops); i++) {
        JsonNode *node = json_array_get_element(ops, i);
        if (JSON_NODE_HOLDS_OBJECT(node) && flag_of(json_node_get_object(node), "caret") && box_of(json_node_get_object(node), "rect", box)) {
            return TRUE;
        }
    }
    return FALSE;
}

char *gui_surface_text(JsonArray *ops)
{
    GString *out = g_string_new(NULL);
    for (guint i = 0; NULL != ops && i < json_array_get_length(ops); i++) {
        JsonNode *node = json_array_get_element(ops, i);
        JsonObject *op = JSON_NODE_HOLDS_OBJECT(node) ? json_node_get_object(node) : NULL;
        if (NULL != op && 0 == g_strcmp0(string_of(op, "o"), "text") && NULL != string_of(op, "text")) {
            g_string_append_printf(out, "%s%s", out->len > 0 ? " " : "", string_of(op, "text"));
        }
    }
    return g_string_free(out, FALSE);
}
