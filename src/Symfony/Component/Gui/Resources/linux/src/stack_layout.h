/* The layout of a stack node: children in a row or column, `spacing` pixels
 * apart; children with a grow weight (set with gui_stack_layout_set_grow)
 * share the free space by weight, the others take their natural size. */
#pragma once

#include <gtk/gtk.h>

G_BEGIN_DECLS

#define GUI_TYPE_STACK_LAYOUT (gui_stack_layout_get_type())
G_DECLARE_FINAL_TYPE(GuiStackLayout, gui_stack_layout, GUI, STACK_LAYOUT, GtkLayoutManager)

typedef void (*GuiAllocatedFunc)(GtkWidget *widget, int width, int height, gpointer data);

GtkLayoutManager *gui_stack_layout_new(GtkOrientation orientation);
void gui_stack_layout_configure(GuiStackLayout *self, GtkOrientation orientation, int spacing);
/* Called after every allocation of the widget, with its size. */
void gui_stack_layout_on_allocated(GuiStackLayout *self, GuiAllocatedFunc func, gpointer data);
void gui_stack_layout_set_grow(GtkWidget *child, int grow);
int gui_stack_layout_get_grow(GtkWidget *child);

G_END_DECLS
