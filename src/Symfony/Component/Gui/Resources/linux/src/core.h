/* What the Linux host decides without a window: GLib and json-glib only, and
 * every function here is unit tested against contract/fixtures. */
#pragma once

#include <glib.h>
#include <json-glib/json-glib.h>

#define GUI_PROTOCOL 1
#define GUI_MAX_FRAME_BYTES (16u * 1024u * 1024u)

/* ---- Frame codec: a u32 big-endian length, then that many bytes of UTF-8 JSON. ---- */

GBytes *gui_frame_encode(const char *json, gsize length);

typedef struct GuiDecoder GuiDecoder;

GuiDecoder *gui_decoder_new(void);
void gui_decoder_free(GuiDecoder *decoder);
/* Appends every complete frame's JSON (a NUL-terminated string, g_free) to
 * `frames`. FALSE when a frame announces more than GUI_MAX_FRAME_BYTES. */
gboolean gui_decoder_feed(GuiDecoder *decoder, const guint8 *bytes, gsize length, GPtrArray *frames, GError **error);

/* ---- Messages ---- */

typedef enum {
    GUI_MSG_UNKNOWN,
    GUI_MSG_AUTH,
    GUI_MSG_HELLO,
    GUI_MSG_PATCH,
    GUI_MSG_FOCUS,
    GUI_MSG_WINDOW,
    GUI_MSG_NOTIFY,
    GUI_MSG_BEEP,
    GUI_MSG_MENU,
    GUI_MSG_CLOSE_REPLY,
    GUI_MSG_BYE,
    GUI_MSG_RESIZE,
    GUI_MSG_EVENT,
    GUI_MSG_KEY,
    GUI_MSG_PASTE,
    GUI_MSG_RECTS,
    GUI_MSG_MENU_SELECT,
    GUI_MSG_APPEARANCE,
    GUI_MSG_OPEN,
    GUI_MSG_CLOSE,
    GUI_MSG_POINTER,
    GUI_MSG_CURSOR,
    GUI_MSG_CONTEXTMENU,
    GUI_MSG_CONTEXTMENU_SELECT,
    GUI_MSG_CLIPBOARD,
    GUI_MSG_RESOURCE,
    GUI_MSG_MEASURE,
    GUI_MSG_METRICS,
    GUI_MSG_SURFACE,
} GuiMessageType;

typedef enum { GUI_OP_CREATE, GUI_OP_UPDATE, GUI_OP_MOVE, GUI_OP_REMOVE, GUI_OP_SPLICE } GuiOpKind;

typedef struct {
    GuiOpKind op;
    gint64 id;
    char *kind;       /* create */
    gint64 parent;    /* create, move; 0 is null (the root) */
    gint64 index;     /* create, move */
    JsonObject *props; /* create, update */
    gint64 from, remove; /* splice: the `ops` of a surface that go */
    JsonArray *insert;   /* splice: those that come in their place */
} GuiOp;

typedef struct {
    char *id;
    char *label;
    gboolean has_shortcut;
    char *shortcut; /* may be NULL with has_shortcut: null */
    gboolean has_separator, separator;
    gboolean has_enabled, enabled;
    gboolean has_checked, checked_null, checked;
    char *role; /* contextmenu: "paste", or NULL */
} GuiMenuItem;

typedef struct {
    char *title;
    GPtrArray *items; /* GuiMenuItem */
} GuiMenu;

typedef struct {
    gint64 id;
    gint64 rect[4];
} GuiRect;

typedef struct {
    GuiMessageType type;
    char *type_name;     /* as received, for unknown types */
    /* auth, hello */
    char *token;
    gint64 protocol;
    char *os;
    gint64 columns, rows;
    double cell_width, cell_height;
    gboolean has_scale;
    double scale;
    char *appearance;    /* hello, appearance (value) */
    gboolean has_capabilities;
    char **capabilities;
    /* patch */
    GPtrArray *ops;      /* GuiOp */
    /* focus, event */
    gint64 node;         /* 0 is null */
    /* window */
    gboolean has_title, title_null; /* window: title null gives back the title of the manifest */
    char *title;         /* window, notify */
    gboolean has_progress, progress_null;
    char *progress_state;
    gboolean has_progress_value, progress_value_null;
    double progress_value;
    /* notify */
    gboolean has_body;
    char *body;
    /* menu */
    GPtrArray *menus;    /* GuiMenu */
    /* close-reply */
    gboolean accept;
    /* bye */
    gboolean has_status;
    gint64 status;
    /* event */
    char *name;
    JsonNode *value;     /* NULL when absent */
    /* key, paste */
    char *key;
    gboolean has_text;
    char *text;          /* key: NULL with has_text is null; paste, clipboard: the text */
    /* rects */
    GArray *rects;       /* GuiRect */
    /* menu-select, contextmenu-select */
    char *id;
    /* contextmenu (node: the canvas; row and column: the cell) */
    GPtrArray *items;      /* GuiMenuItem: a separator, or an id and a label */
    /* open */
    char **paths;
    /* pointer (node: the canvas) */
    char *action;          /* press, release, move, leave, wheel */
    gint64 row, column;    /* the cell under the pointer */
    char *button;          /* left, middle, right; NULL is null */
    char **modifiers;      /* ctrl, shift, alt, super */
    gboolean has_scroll;   /* rows and columns, with wheel only */
    gint64 scroll_rows, scroll_columns;
    gboolean has_point;    /* on a surface: the pixels from its corner, and with wheel, those to scroll by */
    double x, y, dx, dy;
    /* resource (id): an image of the surfaces */
    char *mime;
    char *data;            /* base64; NULL is null: drawn no more */
    /* measure (request, font, texts), metrics (request, metrics, widths) */
    gint64 request;
    JsonObject *font;
    char **texts;
    double metrics[4];     /* ascent, descent, line gap, height of capitals */
    GArray *widths;        /* double */
    /* surface (node): its size in pixels */
    double width, height;
    /* cursor (node: the canvas): a CSS cursor keyword of the contract, "default" for one it does not list */
    char *shape;
} GuiMessage;

/* TRUE for a CSS cursor keyword the contract lists ($defs.cursor) */
gboolean gui_cursor_shape_known(const char *shape);

GuiMessage *gui_message_new(GuiMessageType type);
void gui_message_free(GuiMessage *message);
G_DEFINE_AUTOPTR_CLEANUP_FUNC(GuiMessage, gui_message_free)

/* NULL with error when the JSON is not an object with a string type, or a
 * known type misses a required member. Unknown types parse as GUI_MSG_UNKNOWN. */
GuiMessage *gui_message_parse(const char *json, gssize length, GError **error);
GuiMessage *gui_message_from_node(JsonNode *node, GError **error);
JsonNode *gui_message_to_node(const GuiMessage *message);
char *gui_message_to_json(const GuiMessage *message);
GBytes *gui_message_to_frame(const GuiMessage *message);

/* Structural JSON equality; numbers compare by value (17 equals 17.0). */
gboolean gui_json_equal(JsonNode *a, JsonNode *b);

/* ---- Node tree ---- */

typedef struct GuiNode GuiNode;
struct GuiNode {
    gint64 id;
    char *kind;
    JsonObject *props;
    GuiNode *parent;
    GPtrArray *children; /* GuiNode, not owned */
};

typedef struct {
    GHashTable *nodes; /* gint64 id -> GuiNode, owned */
    GuiNode *root;
} GuiTree;

/* What a patch changed, for the reconciler. Ids are gint64. */
typedef struct {
    GArray *created;
    GArray *updated;  /* nodes whose props changed, not counting created ones */
    GArray *removed;  /* every removed node, descendants included */
    GArray *relinked; /* parents whose list of children changed */
} GuiChanges;

GuiTree *gui_tree_new(void);
void gui_tree_free(GuiTree *tree);
GuiNode *gui_tree_get(GuiTree *tree, gint64 id);
void gui_changes_init(GuiChanges *changes);
void gui_changes_clear(GuiChanges *changes);
/* Applies the ops in order. Ops on unknown nodes are skipped and reported in
 * `error` (the rest still apply); returns FALSE then. */
gboolean gui_tree_apply(GuiTree *tree, const GuiMessage *patch, GuiChanges *changes, GError **error);
/* The prop a user event changes on a control of a kind, as the application takes it: it does not send it back
 * (Gui's HostEvent::acknowledge), so an update of the node's other props must not put the old one back.
 * change and submit: the value of a textfield, password, textarea or number; change: the value of a slider;
 * toggle: checked (checkbox), expanded (disclosure); select: selected (popup, listbox, list), checked (multiple
 * list, an array); tab: active. NULL for any other event. */
const char *gui_acknowledged_prop(const char *kind, const char *event, JsonNode *value);
/* Sets that prop of the node to the value (a copy); TRUE when it changed. */
gboolean gui_tree_acknowledge(GuiTree *tree, gint64 id, const char *event, JsonNode *value);
/* {id, kind, props (keys sorted, null props dropped), children}, or null without a root. */
JsonNode *gui_tree_to_node(GuiTree *tree);

/* Props helpers: defaults when absent or null. */
const char *gui_prop_string(JsonObject *props, const char *name, const char *fallback);
gint64 gui_prop_int(JsonObject *props, const char *name, gint64 fallback);
double gui_prop_double(JsonObject *props, const char *name, double fallback);
gboolean gui_prop_bool(JsonObject *props, const char *name, gboolean fallback);
gboolean gui_prop_is_null(JsonObject *props, const char *name);
JsonArray *gui_prop_array(JsonObject *props, const char *name);
JsonObject *gui_prop_object(JsonObject *props, const char *name);

/* ---- maxLength ---- */

/* The maxLength of a textfield or textarea in characters (code points, like PHP's mb_strlen), or -1
 * for none: absent, null or negative. */
gint64 gui_max_length(JsonObject *props);
/* How many bytes of `text` (`len` bytes, -1: up to its NUL) an edit may insert under `limit`
 * (-1: no limit): all of it, else its first characters up to the limit. The value had `length`
 * characters, of which the edit replaces `removed`; a value already past the limit may be edited as
 * long as it gets no longer, as the application allows. */
gsize gui_max_length_keep(glong length, glong removed, const char *text, gssize len, gint64 limit);

/* ---- Keys ---- */

enum { GUI_MOD_CTRL = 1, GUI_MOD_SHIFT = 2, GUI_MOD_ALT = 4, GUI_MOD_SUPER = 8 };

/* The Tui name of a named key's GDK keyval (enter, page_up, f5...), else NULL. */
const char *gui_keyval_name(guint keyval);
gboolean gui_keyval_is_modifier(guint keyval);
/* The Tui key id for a key press, with `unicode` what gdk_keyval_to_unicode
 * gives. NULL for a lone modifier or a key without a name. `text` gets the
 * typed text when no ctrl, alt or super is held, else NULL. */
char *gui_key_id(guint keyval, gunichar unicode, guint mods, char **text);
/* A Tui key id as a GTK accelerator ("ctrl+s" -> "<Control>s"), or NULL. */
char *gui_key_accel(const char *key_id);
/* What an input method commits, as typed keys: one per character (a base
 * character with the marks, joiners, variation selectors and modifiers that
 * go with it), the key its lowercase with shift+ for an uppercase letter,
 * space for a space, and the text the character. Control characters are
 * dropped. A flat array: key, text, key, text..., NULL-terminated. */
char **gui_committed_keys(const char *text);

/* The end of the character (grapheme) a text, not empty, starts with, and the cells it takes. */
const char *gui_next_character(const char *text, int *cells);

/* ---- Manifest and launch ---- */

typedef struct {
    char *extension;   /* without the dot */
    char *name;
    char *mime_type;   /* application/x-<id>-<extension> when the manifest has null */
    gboolean generated; /* the mime type is ours: package.sh installs shared-mime-info XML for it */
    char *role;        /* editor, viewer */
} GuiFileAssociation;

typedef struct {
    char *dir; /* the directory holding the manifest */
    char *name, *id, *version, *description, *publisher, *copyright, *homepage;
    gboolean single_instance;
    char *title;
    gint64 width, height, min_width, min_height;
    gboolean resizable, remember_geometry;
    char *theme; /* system, light, dark */
    char *font_family; /* NULL: the platform's monospace */
    double font_size;
    gboolean menu_native, menu_about, menu_quit;
    char *mode; /* embedded, custom, system, elephc, dev */
    char *command;
    char **args;
    char *php_path, *php_min_version;
    char **env_pass;
    char **env_set; /* KEY=VALUE */
    char *log_file, *log_level;
    /* app.category as freedesktop Categories; app.fileAssociations; app.urlSchemes.
     * The icon is a build input (package.sh --icon), not a manifest field. */
    char **categories;
    GPtrArray *file_associations; /* GuiFileAssociation */
    char **url_schemes;
    gboolean keep_environment; /* --dev: the developer's whole environment */
} GuiManifest;

GuiManifest *gui_manifest_parse(const char *json, gssize length, const char *dir, GError **error);
GuiManifest *gui_manifest_load(const char *path, GError **error);
/* For --dev: no manifest, run `command` as given. */
GuiManifest *gui_manifest_dev(char **command);
void gui_manifest_free(GuiManifest *manifest);
G_DEFINE_AUTOPTR_CLEANUP_FUNC(GuiManifest, gui_manifest_free)

/* -1, 0 or 1, comparing dotted numeric versions ("8.2.10" > "8.2.9"). */
int gui_version_compare(const char *a, const char *b);
/* `php` is the php found for system mode, ignored otherwise. */
char **gui_launch_argv(const GuiManifest *manifest, const char *php, GError **error);
gboolean gui_env_allowed(const char *name, char **pass);
char **gui_launch_env(char **inherited, const GuiManifest *manifest, const char *address, const char *token);

char *gui_new_token(void);
gboolean gui_token_equal(const char *expected, const char *given);

/* ---- Close flow ---- */

typedef enum {
    GUI_CLOSE_IDLE,
    GUI_CLOSE_ASKED,    /* close sent, waiting 4 s for close-reply */
    GUI_CLOSE_ACCEPTED, /* accepted, waiting for bye and exit */
    GUI_CLOSE_BYE,      /* bye received, waiting 15 s for exit */
    GUI_CLOSE_FORCING,  /* the force-quit question is shown */
    GUI_CLOSE_DONE,
} GuiCloseState;

typedef enum {
    GUI_DO_NOTHING,
    GUI_DO_SEND_CLOSE,   /* send close, start the 4 s reply timer */
    GUI_DO_KEEP_OPEN,    /* stop the timers, keep the window */
    GUI_DO_WAIT_EXIT,    /* (re)start the 15 s exit timer */
    GUI_DO_ASK_FORCE,    /* stop the timers, ask "<name> is not responding. Force quit?" */
    GUI_DO_KILL,         /* force quit; the exit then closes the window */
    GUI_DO_CLOSE_WINDOW, /* the process is gone: close */
} GuiCloseAction;

typedef struct {
    GuiCloseState state;
} GuiCloseFlow;

GuiCloseAction gui_close_requested(GuiCloseFlow *flow, gboolean connected);
GuiCloseAction gui_close_reply(GuiCloseFlow *flow, gboolean accept);
GuiCloseAction gui_close_bye(GuiCloseFlow *flow);
GuiCloseAction gui_close_timeout(GuiCloseFlow *flow);
GuiCloseAction gui_close_force_answer(GuiCloseFlow *flow, gboolean force);
GuiCloseAction gui_close_exited(GuiCloseFlow *flow);

/* ---- Geometry and cells ---- */

void gui_grid_size(double width, double height, double cell_width, double cell_height, gint64 *columns, gint64 *rows);
void gui_rect_cells(double x, double y, double width, double height, double cell_width, double cell_height, gint64 out[4]);
/* The cell a point of a canvas falls in, from its top-left corner, rounded down (also past its edges) */
void gui_pointer_cell(double x, double y, double cell_width, double cell_height, gint64 *row, gint64 *column);
/* Adds a wheel delta (positive down and right) to what is kept (*rows, *columns): notches, a row or a column each,
 * else pixels, per cell. TRUE with the whole cells to send in *out_rows, *out_columns, the rest kept; what was kept
 * one way is dropped when the wheel turns the other way. */
gboolean gui_wheel_add(double *rows, double *columns, double dx, double dy, gboolean notches, double cell_width, double cell_height,
    gint64 *out_rows, gint64 *out_columns);
char *gui_geometry_to_json(gint64 width, gint64 height, gboolean maximized);
gboolean gui_geometry_parse(const char *json, gint64 *width, gint64 *height, gboolean *maximized);

/* ---- Styling ---- */

/* Pango markup for label runs; `fg` and `bg` are the colours reverse swaps in when a run has none. */
char *gui_runs_markup(JsonArray *runs, const char *fg, const char *bg);
/* CSS for a node's style prop, scoped to `.gui-n<id>`; "" when it has none. */
char *gui_style_css(gint64 id, JsonObject *style);
gboolean gui_color_parse(const char *color, double rgb[3]);

/* ---- Packaging ---- */

char *gui_desktop_entry(const GuiManifest *manifest, const char *exec);
/* freedesktop Categories for a contract category ("developer-tools" -> "Development;"). */
const char *gui_desktop_categories(const char *category);
/* shared-mime-info XML for the mime types the manifest left null, or NULL when there are none. */
char *gui_mime_xml(const GuiManifest *manifest);
