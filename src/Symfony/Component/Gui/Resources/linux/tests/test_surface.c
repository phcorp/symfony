/* What src/surface.c draws, read back from the pixels of an image, and what it measures. */
#include "../src/surface.h"

#include <math.h>
#include <string.h>

typedef struct {
    cairo_surface_t *surface;
    int scale;
} Drawn;

static JsonArray *parse(const char *json)
{
    g_autoptr(JsonParser) parser = json_parser_new();
    g_autoptr(GError) error = NULL;
    json_parser_load_from_data(parser, json, -1, &error);
    g_assert_no_error(error);
    return json_array_ref(json_node_get_array(json_parser_get_root(parser)));
}

/* On white, at two pixels a point */
static Drawn draw(GuiSurfaces *surfaces, const char *json, int width, int height)
{
    g_autoptr(JsonArray) ops = parse(json);
    Drawn drawn = {cairo_image_surface_create(CAIRO_FORMAT_ARGB32, width * 2, height * 2), 2};
    cairo_t *cr = cairo_create(drawn.surface);
    cairo_set_source_rgb(cr, 1, 1, 1);
    cairo_paint(cr);
    cairo_scale(cr, 2, 2);
    gui_surfaces_draw(surfaces, cr, ops, 2);
    g_assert_cmpint(cairo_status(cr), ==, CAIRO_STATUS_SUCCESS);
    cairo_destroy(cr);
    cairo_surface_flush(drawn.surface);
    return drawn;
}

static guint32 pixel(Drawn drawn, double x, double y)
{
    const guchar *data = cairo_image_surface_get_data(drawn.surface);
    return ((const guint32 *) (const void *) (data + (int) (y * 2) * cairo_image_surface_get_stride(drawn.surface)))[(int) (x * 2)] & 0xffffff;
}

static int red(Drawn drawn, double x, double y)
{
    return (int) (pixel(drawn, x, y) >> 16);
}

#define WITH(drawn, json) \
    for (Drawn drawn = draw(surfaces, json, 100, 60); NULL != drawn.surface; cairo_surface_destroy(drawn.surface), drawn.surface = NULL)

static void test_shapes(void)
{
    GuiSurfaces *surfaces = gui_surfaces_new(NULL);
    WITH(d, "[{\"o\":\"fill\",\"rect\":[10,10,40,40],\"radii\":[12,12,0,0,12,12,0,0],\"color\":[255,0,0,1]}]") {
        g_assert_cmphex(pixel(d, 11, 11), ==, 0xffffff);
        g_assert_cmphex(pixel(d, 48.5, 10.5), ==, 0xff0000);
        g_assert_cmphex(pixel(d, 48.5, 48.5), ==, 0xffffff);
        g_assert_cmphex(pixel(d, 10.5, 48.5), ==, 0xff0000);
    }
    WITH(d, "[{\"o\":\"ring\",\"rect\":[10,10,40,40],\"inner\":[14,14,32,32],\"color\":[0,0,255,1]}]") {
        g_assert_cmphex(pixel(d, 12, 30), ==, 0x0000ff);
        g_assert_cmphex(pixel(d, 30, 30), ==, 0xffffff);
    }
    WITH(d, "[{\"o\":\"clip\",\"rect\":[0,0,10,60]},{\"o\":\"fill\",\"rect\":[0,0,100,10],\"color\":[0,0,255,1]},{\"o\":\"pop\"},"
            "{\"o\":\"transform\",\"matrix\":[1,0,0,1,50,0]},{\"o\":\"opacity\",\"opacity\":0.5},{\"o\":\"fill\",\"rect\":[0,0,10,10],\"color\":[0,0,0,1]},"
            "{\"o\":\"fill\",\"rect\":[0,0,10,10],\"color\":[0,0,0,1]},{\"o\":\"pop\"},{\"o\":\"pop\"},{\"o\":\"fill\",\"rect\":[0,20,10,10],\"color\":[0,128,0,1]}]") {
        g_assert_cmphex(pixel(d, 5, 5), ==, 0x0000ff);
        g_assert_cmphex(pixel(d, 15, 5), ==, 0xffffff);
        g_assert_cmpint(abs(red(d, 55, 5) - 128), <=, 2); /* translucent together, not one over the other */
        g_assert_cmphex(pixel(d, 5, 25), ==, 0x008000);
    }
    WITH(d, "[{\"o\":\"gradient\",\"rect\":[0,0,100,60],\"line\":[40,0,60,0],\"stops\":[[0,[255,0,0,1]],[1,[0,0,255,1]]]}]") {
        g_assert_cmphex(pixel(d, 5, 30), ==, 0xff0000);
        g_assert_cmphex(pixel(d, 95, 30), ==, 0x0000ff);
        g_assert_cmpint(abs(red(d, 50, 30) - 128), <=, 6);
    }
    WITH(d, "[{\"o\":\"gradient\",\"rect\":[0,0,100,60],\"ellipse\":[50,30,40,20],\"stops\":[[0,[255,0,0,1]],[1,[0,0,255,1]]]}]") {
        g_assert_cmpint(red(d, 50, 30), >, 240);
        g_assert_cmpint(abs(red(d, 70, 30) - red(d, 50, 40)), <=, 6);
        g_assert_cmphex(pixel(d, 95, 30), ==, 0x0000ff);
    }
    gui_surfaces_free(surfaces);
}

static void test_shadows(void)
{
    GuiSurfaces *surfaces = gui_surfaces_new(NULL);
    for (int again = 0; again < 2; again++) { /* drawn, then from the cache */
        WITH(d, "[{\"o\":\"shadow\",\"rect\":[30,20,40,20],\"hole\":[30,20,40,20],\"blur\":8,\"color\":[0,0,0,1]}]") {
            g_assert_cmphex(pixel(d, 50, 30), ==, 0xffffff);
            g_assert_cmpint(red(d, 50, 41), <, 200);
            g_assert_cmpint(red(d, 50, 41), >, 60);
            g_assert_cmphex(pixel(d, 50, 58), ==, 0xffffff);
        }
        WITH(d, "[{\"o\":\"shadow\",\"rect\":[30,20,40,20],\"hole\":[30,20,40,20],\"blur\":8,\"color\":[0,0,0,1],\"inset\":true}]") {
            g_assert_cmphex(pixel(d, 50, 42), ==, 0xffffff);
            g_assert_cmpint(red(d, 50, 20.5), <, 200);
            g_assert_cmpint(red(d, 50, 30), >, 230);
        }
    }
    gui_surfaces_free(surfaces);
}

static void test_images(void)
{
    GuiSurfaces *surfaces = gui_surfaces_new(NULL);
    cairo_surface_t *image = cairo_image_surface_create(CAIRO_FORMAT_ARGB32, 2, 2);
    cairo_t *cr = cairo_create(image);
    cairo_set_source_rgb(cr, 1, 0, 0);
    cairo_rectangle(cr, 0, 0, 2, 1);
    cairo_fill(cr);
    cairo_set_source_rgb(cr, 0, 0, 1);
    cairo_rectangle(cr, 0, 1, 2, 1);
    cairo_fill(cr);
    cairo_destroy(cr);
    g_autofree char *path = g_build_filename(g_get_tmp_dir(), "gui-test-surface.png", NULL);
    g_assert_cmpint(cairo_surface_write_to_png(image, path), ==, CAIRO_STATUS_SUCCESS);
    cairo_surface_destroy(image);
    g_autofree char *bytes = NULL;
    gsize length = 0;
    g_assert_true(g_file_get_contents(path, &bytes, &length, NULL));
    remove(path);
    g_autofree char *data = g_base64_encode((const guchar *) bytes, length);
    gui_surfaces_resource(surfaces, "a", "image/png", data);
    const char *json = "[{\"o\":\"image\",\"image\":\"a\",\"rect\":[0,0,20,20],\"pixelated\":true},"
                       "{\"o\":\"tiles\",\"image\":\"a\",\"rect\":[40,0,40,20],\"tile\":[40,0,10,10],\"step\":[10,10],\"count\":[4,2],\"pixelated\":true}]";
    WITH(d, json) {
        g_assert_cmphex(pixel(d, 10, 5), ==, 0xff0000);
        g_assert_cmphex(pixel(d, 10, 15), ==, 0x0000ff);
        g_assert_cmphex(pixel(d, 75, 12), ==, 0xff0000);
        g_assert_cmphex(pixel(d, 75, 18), ==, 0x0000ff);
        g_assert_cmphex(pixel(d, 90, 5), ==, 0xffffff);
    }
    gui_surfaces_resource(surfaces, "a", NULL, NULL);
    WITH(d, json) {
        g_assert_cmphex(pixel(d, 10, 5), ==, 0xffffff);
    }
    /* Not an image: nothing */
    gui_surfaces_resource(surfaces, "a", "image/png", "AAAA");
    g_test_expect_message(NULL, G_LOG_LEVEL_MESSAGE, "image a: *");
    WITH(d, json) {
        g_assert_cmphex(pixel(d, 10, 5), ==, 0xffffff);
    }
    g_test_assert_expected_messages();
    gui_surfaces_free(surfaces);
}

/* Lines are laid out with what `measure` answers: the ink must be as wide */
static void test_text(void)
{
    GuiSurfaces *surfaces = gui_surfaces_new("DejaVu Sans");
    static const char *const families[] = {"serif", "sans-serif", "monospace", "system-ui"};
    for (guint i = 0; i < G_N_ELEMENTS(families); i++) {
        for (int letters = 0; letters < 2; letters++) {
            g_autofree char *font = g_strdup_printf("{\"family\":[\"%s\"],\"size\":20,\"weight\":400}", families[i]);
            g_autofree char *fonts = g_strdup_printf("[%s]", font);
            g_autoptr(JsonArray) parsed = parse(fonts);
            JsonObject *described = json_array_get_object_element(parsed, 0);
            double expected = gui_surfaces_width(surfaces, described, "Hllll") + gui_surfaces_width(surfaces, described, " ") + gui_surfaces_width(surfaces, described, "lllH") + 30.0 * letters;
            double metrics[4];
            gui_surfaces_metrics(surfaces, described, metrics);
            g_assert_cmpfloat(metrics[0], >, metrics[3]);
            g_assert_cmpfloat(metrics[3], >, 8);
            g_assert_cmpfloat(metrics[1], >, 1);
            g_autofree char *json = g_strdup_printf("[{\"o\":\"text\",\"x\":10,\"y\":40,\"text\":\"Hllll lllH\",\"font\":%s,\"color\":[0,0,0,1],\"letterSpacing\":%d}]", font, 3 * letters);
            Drawn d = draw(surfaces, json, 300, 60);
            double first = -1;
            double last = -1;
            for (double x = 0; x < 300; x += 0.5) {
                for (double y = 10; y < 55; y += 0.5) {
                    if (red(d, x, y) < 128) {
                        first = first < 0 ? x : first;
                        last = x;
                    }
                }
            }
            cairo_surface_destroy(d.surface);
            g_assert_cmpfloat(fabs(first - 10), <=, 3);
            g_assert_cmpfloat(fabs(last - 10 - expected + 3 * letters), <=, 3.5);
        }
    }
    gui_surfaces_free(surfaces);
}

/* Any numbers, any types: nothing past the end of an array, no size past an integer. With AddressSanitizer */
static void test_anything(void)
{
    GuiSurfaces *surfaces = gui_surfaces_new(NULL);
    WITH(d, "[42,null,{},{\"o\":3},{\"o\":\"blur\"},{\"o\":\"pop\"},{\"o\":\"fill\",\"rect\":[1,2],\"color\":[0,0,0,1]},{\"o\":\"fill\",\"rect\":[0,0,9,9],\"color\":\"red\"},"
            "{\"o\":\"poly\",\"points\":[1],\"color\":[0,0,0,1]},{\"o\":\"stroke\",\"points\":[0,0,5],\"width\":-1,\"dash\":[0,0],\"color\":[0,0,0,1]},"
            "{\"o\":\"text\",\"text\":\"a\"},{\"o\":\"image\",\"image\":\"none\",\"rect\":[0,0,5,5]},{\"o\":\"gradient\",\"rect\":[0,0,9,9],\"line\":[0,0,0,0],\"stops\":[[0],[1,2],3]},"
            "{\"o\":\"shadow\",\"rect\":[0,0,1e300,1e300],\"hole\":[0,0,1,1],\"blur\":1e300,\"color\":[0,0,0,1]},"
            "{\"o\":\"shadow\",\"rect\":[0,0,9e15,9e15],\"hole\":[0,0,9e15,9e15],\"blur\":5,\"color\":[0,0,0,1],\"inset\":true},"
            "{\"o\":\"transform\",\"matrix\":[0,0,0,0,0,0]},{\"o\":\"opacity\",\"opacity\":0.2},{\"o\":\"clip\",\"rect\":[]}]") {
        g_assert_nonnull(d.surface);
    }
    WITH(d, "[{\"o\":\"fill\",\"rect\":[0,0,10,10],\"color\":[255,0,0,1]}]") {
        g_assert_cmphex(pixel(d, 5, 5), ==, 0xff0000); /* after all of it */
    }
    gui_surfaces_free(surfaces);
}

static void test_contract(void)
{
    g_autoptr(JsonParser) parser = json_parser_new();
    g_assert_true(json_parser_load_from_file(parser, CONTRACT_DIR "/fixtures/messages.json", NULL));
    JsonArray *messages = json_node_get_array(json_parser_get_root(parser));
    JsonArray *ops = NULL;
    for (guint i = 0; i < json_array_get_length(messages); i++) {
        JsonObject *entry = json_array_get_object_element(messages, i);
        if (0 == strcmp(json_object_get_string_member(entry, "name"), "patch-surface")) {
            JsonObject *created = json_array_get_object_element(json_object_get_array_member(json_object_get_object_member(entry, "message"), "ops"), 0);
            ops = json_object_get_array_member(json_object_get_object_member(created, "props"), "ops");
        }
    }
    g_assert_nonnull(ops);
    GuiSurfaces *surfaces = gui_surfaces_new(NULL);
    double caret[4];
    cairo_surface_t *surface = cairo_image_surface_create(CAIRO_FORMAT_ARGB32, 800, 600);
    cairo_t *cr = cairo_create(surface);
    gui_surfaces_draw(surfaces, cr, ops, 1);
    g_assert_cmpint(cairo_status(cr), ==, CAIRO_STATUS_SUCCESS);
    cairo_destroy(cr);
    cairo_surface_destroy(surface);
    g_autofree char *text = gui_surface_text(ops);
    g_assert_cmpuint(strlen(text), >, 0);
    g_assert_false(gui_surface_caret(ops, caret));
    g_autoptr(JsonArray) focused = parse("[{\"o\":\"fill\",\"rect\":[1,2,3,4],\"color\":[0,0,0,1]},{\"o\":\"fill\",\"rect\":[5,6,1,20],\"color\":[0,0,0,1],\"caret\":true}]");
    g_assert_true(gui_surface_caret(focused, caret));
    g_assert_cmpfloat(caret[0], ==, 5);
    g_assert_cmpfloat(caret[3], ==, 20);
    gui_surfaces_free(surfaces);
}

int main(int argc, char **argv)
{
    g_test_init(&argc, &argv, NULL);
    g_test_add_func("/surface/shapes", test_shapes);
    g_test_add_func("/surface/shadows", test_shadows);
    g_test_add_func("/surface/images", test_images);
    g_test_add_func("/surface/text", test_text);
    g_test_add_func("/surface/anything", test_anything);
    g_test_add_func("/surface/contract", test_contract);
    return g_test_run();
}
