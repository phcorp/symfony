package org.symfony.gui;

import android.graphics.*;
import android.os.Build;
import android.text.TextPaint;
import java.util.*;
import org.json.*;

/**
 * The fonts of surfaces: what `measure` answers is the width of what `text` draws, as both come from
 * here. For one thread: the paints change with what they draw.
 */
final class SurfaceFonts {
  /** A font as the application asks for it, its sizes in device-independent pixels. */
  static final class Font {
    final TextPaint paint;

    /** Of lowercase letters as small capitals; null without them. */
    final TextPaint small;

    Font(Typeface face, float size, boolean smallCaps) {
      paint = paint(face, size);
      small = smallCaps ? paint(face, size * 0.7f) : null;
    }

    static TextPaint paint(Typeface face, float size) {
      // Advances that follow the size, so that they are the same at every scale
      TextPaint paint =
          new TextPaint(Paint.ANTI_ALIAS_FLAG | Paint.SUBPIXEL_TEXT_FLAG | Paint.LINEAR_TEXT_FLAG);
      paint.setHinting(Paint.HINTING_OFF);
      paint.setTypeface(face);
      paint.setTextSize(size);
      return paint;
    }

    /** The advance of a text, without letter spacing. */
    float width(String text, boolean rtl) {
      return run(null, text, 0, 0, rtl, 0);
    }

    /** Draws a text from its left edge, on its baseline, and returns its advance. */
    float run(Canvas canvas, String text, float x, float y, boolean rtl, float spacing) {
      if (small == null) return piece(canvas, paint, text, x, y, rtl, spacing);
      float width = 0;
      for (int start = 0; start < text.length(); ) {
        boolean lower = lower(text, start);
        int end = start;
        while (end < text.length() && lower(text, end) == lower)
          end += Character.charCount(text.codePointAt(end));
        String part = text.substring(start, end);
        width +=
            piece(
                canvas,
                lower ? small : paint,
                lower ? part.toUpperCase(Locale.ROOT) : part,
                x + width,
                y,
                rtl,
                spacing);
        start = end;
      }
      return width;
    }

    static boolean lower(String text, int index) {
      int character = text.codePointAt(index);
      return Character.isLowerCase(character) && Character.toUpperCase(character) != character;
    }

    static float piece(
        Canvas canvas, TextPaint paint, String text, float x, float y, boolean rtl, float spacing) {
      paint.setLetterSpacing(spacing / paint.getTextSize());
      paint.setFontFeatureSettings(spacing == 0 ? null : "'liga' 0, 'clig' 0");
      int length = text.length();
      // Android has half of the spacing on each side of a character, CSS all of it after
      if (canvas != null)
        canvas.drawTextRun(text, 0, length, 0, length, x - spacing / 2, y, rtl, paint);
      // Not measureText(), which rounds up
      return paint.getRunAdvance(text, 0, length, 0, length, rtl, length);
    }
  }

  private static final Typeface DEFAULT = Typeface.create("no such family", Typeface.NORMAL);

  private final Map<String, Font> fonts = new HashMap<>();

  /** Operations keep their fonts, whose texts are slow to write again for each word. */
  private final Map<JSONObject, Font> known = new WeakHashMap<>();

  Font font(JSONObject spec) {
    if (spec == null) spec = new JSONObject();
    Font font = known.get(spec);
    if (font != null) return font;
    String key = spec.toString();
    font = fonts.get(key);
    if (font == null) {
      font = new Font(typeface(spec), size(spec), spec.optBoolean("smallCaps"));
      // A size that is animated makes many of them
      if (fonts.size() > 500) fonts.clear();
      fonts.put(key, font);
    }
    known.put(spec, font);
    return font;
  }

  static float size(JSONObject spec) {
    return Math.max(1, (float) spec.optDouble("size", 16));
  }

  static Typeface typeface(JSONObject spec) {
    Typeface family = null;
    JSONArray families = spec.optJSONArray("family");
    for (int i = 0; family == null && families != null && i < families.length(); ++i)
      family = family(families.optString(i));
    if (family == null) family = Typeface.SERIF;
    int weight = Math.max(1, Math.min(1000, spec.optInt("weight", 400)));
    boolean italic = spec.optBoolean("italic");
    if (Build.VERSION.SDK_INT >= 28) return Typeface.create(family, weight, italic);
    return Typeface.create(
        family, (weight >= 600 ? Typeface.BOLD : 0) | (italic ? Typeface.ITALIC : 0));
  }

  /** null for a family the system does not have. */
  static Typeface family(String name) {
    switch (name.toLowerCase(Locale.ROOT)) {
      case "system-ui":
      case "ui-sans-serif":
      case "-apple-system":
      case "blinkmacsystemfont":
      case "sans-serif":
      case "roboto":
        return Typeface.SANS_SERIF;
      case "serif":
      case "ui-serif":
        return Typeface.SERIF;
      case "monospace":
      case "ui-monospace":
        return Typeface.MONOSPACE;
      case "fantasy":
        return null;
      default:
        Typeface family = Typeface.create(name, Typeface.NORMAL);
        return family.equals(DEFAULT) ? null : family;
    }
  }

  /** The answer to a `measure`. */
  JSONObject measure(JSONObject message) throws JSONException {
    Font font = font(message.optJSONObject("font"));
    Paint.FontMetrics metrics = font.paint.getFontMetrics();
    Path capital = new Path();
    font.paint.getTextPath("H", 0, 1, 0, 0, capital);
    RectF bounds = new RectF();
    capital.computeBounds(bounds, true);
    JSONArray texts = message.getJSONArray("texts"), widths = new JSONArray();
    for (int i = 0; i < texts.length(); ++i) {
      String text = texts.getString(i);
      widths.put((double) (text.isEmpty() ? 0 : font.width(text, rtl(text))));
    }
    return new JSONObject()
        .put("type", "metrics")
        .put("id", message.getInt("id"))
        .put("ascent", (double) -metrics.ascent)
        .put("descent", (double) metrics.descent)
        .put("lineGap", (double) Math.max(0, metrics.leading))
        .put("capHeight", (double) -bounds.top)
        .put("widths", widths);
  }

  static boolean rtl(String text) {
    for (int i = 0; i < text.length(); i += Character.charCount(text.codePointAt(i))) {
      byte direction = Character.getDirectionality(text.codePointAt(i));
      if (direction == Character.DIRECTIONALITY_LEFT_TO_RIGHT) return false;
      if (direction == Character.DIRECTIONALITY_RIGHT_TO_LEFT
          || direction == Character.DIRECTIONALITY_RIGHT_TO_LEFT_ARABIC) return true;
    }
    return false;
  }
}
