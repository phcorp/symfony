/* The drawing of a `surface`: the operations of the application ($defs.drawing in contract/protocol.json), in pixels,
 * with cairo and Pango. What `measure` answers comes from here too, so that a text is as wide drawn as laid out. */
#pragma once

#include <cairo.h>
#include <json-glib/json-glib.h>
#include <pango/pango.h>

typedef struct GuiSurfaces GuiSurfaces;

/* `system`: the family of system-ui, the interface's font */
GuiSurfaces *gui_surfaces_new(const char *system);
void gui_surfaces_free(GuiSurfaces *surfaces);

/* Whether images in SVG are drawn: it takes a loader of gdk-pixbuf, which may not be installed */
gboolean gui_surfaces_svg(void);

/* An image the surfaces draw, its bytes in base64; NULL: they draw it no more */
void gui_surfaces_resource(GuiSurfaces *surfaces, const char *id, const char *mime, const char *data);

/* `font` as in the contract; `metrics`: ascent, descent, line gap and height of capitals */
void gui_surfaces_metrics(GuiSurfaces *surfaces, JsonObject *font, double metrics[4]);
double gui_surfaces_width(GuiSurfaces *surfaces, JsonObject *font, const char *text);

/* Draws, `scale` being the device pixels in one of cairo's units */
void gui_surfaces_draw(GuiSurfaces *surfaces, cairo_t *cr, JsonArray *ops, double scale);

/* Where an input method composes: the box of the caret; FALSE when none is drawn */
gboolean gui_surface_caret(JsonArray *ops, double box[4]);

/* Its texts, for tests and assistive technologies */
char *gui_surface_text(JsonArray *ops);

/* The CSS of a font, for the native controls over a surface */
char *gui_surfaces_font_css(GuiSurfaces *surfaces, JsonObject *font);
