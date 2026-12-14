package org.symfony.gui;

import android.graphics.*;
import java.util.*;
import org.json.*;

/** Draws the operations of a surface (`drawing` in protocol.json). */
final class SurfacePainter {
  /** The images the application sent (`resource`), by id. */
  static final class Images {
    /** Larger ones are drawn from fewer pixels: a hardware canvas refuses them. */
    static final int MAX_SIDE = 4096;

    private final Map<String, Bitmap> bitmaps = new HashMap<>();

    /** null for data that is not an image Android reads, like SVG. From any thread. */
    static Bitmap decode(JSONObject message) {
      if (message.isNull("data")) return null;
      try {
        byte[] data =
            android.util.Base64.decode(message.optString("data"), android.util.Base64.DEFAULT);
        BitmapFactory.Options options = new BitmapFactory.Options();
        options.inJustDecodeBounds = true;
        BitmapFactory.decodeByteArray(data, 0, data.length, options);
        options.inJustDecodeBounds = false;
        options.inScaled = false;
        options.inSampleSize = 1;
        while (Math.max(options.outWidth, options.outHeight) / options.inSampleSize > MAX_SIDE)
          options.inSampleSize *= 2;
        return BitmapFactory.decodeByteArray(data, 0, data.length, options);
      } catch (IllegalArgumentException | OutOfMemoryError unreadable) {
        return null;
      }
    }

    void put(String id, Bitmap bitmap) {
      if (bitmap == null) bitmaps.remove(id);
      else bitmaps.put(id, bitmap);
    }

    Bitmap get(String id) {
      return bitmaps.get(id);
    }
  }

  static final int MAX_TILES = 65536;
  static final double MAX_SHADOW_PIXELS = 16_000_000;

  private final SurfaceFonts fonts;
  private final Images images;
  private final Paint paint = new Paint();
  private final Map<String, Bitmap> shadows = new HashMap<>();

  SurfacePainter(SurfaceFonts fonts, Images images) {
    this.fonts = fonts;
    this.images = images;
  }

  /**
   * @param canvas one whose unit is a device-independent pixel
   * @param scale the pixels of the screen in one, for blurred shadows
   */
  void draw(Canvas canvas, JSONArray ops, float scale) {
    int depth = 0, saved = canvas.save();
    for (int i = 0; ops != null && i < ops.length(); ++i) {
      JSONObject op = ops.optJSONObject(i);
      if (op == null) continue;
      switch (op.optString("o")) {
        case "clip":
          {
            canvas.save();
            ++depth;
            RectF rect = box(op, "rect");
            float[] radii = radii(op, "radii");
            if (rect == null) canvas.clipRect(0, 0, 0, 0);
            else if (radii == null) canvas.clipRect(rect);
            else canvas.clipPath(path(rect, radii));
            break;
          }
        case "transform":
          {
            canvas.save();
            ++depth;
            float[] m = numbers(op, "matrix");
            if (m.length != 6) break;
            Matrix matrix = new Matrix();
            matrix.setValues(new float[] {m[0], m[2], m[4], m[1], m[3], m[5], 0, 0, 1});
            canvas.concat(matrix);
            break;
          }
        case "opacity":
          canvas.saveLayerAlpha(
              null,
              (int)
                  Math.round(Math.max(0, Math.min(1, op.optDouble("opacity", 1))) * 255));
          ++depth;
          break;
        case "pop":
          if (depth > 0) {
            canvas.restore();
            --depth;
          }
          break;
        default:
          operation(canvas, op, scale);
      }
    }
    canvas.restoreToCount(saved);
  }

  private void operation(Canvas canvas, JSONObject op, float scale) {
    Integer color = color(op.optJSONArray("color"));
    RectF rect = box(op, "rect");
    paint.reset();
    paint.setAntiAlias(true);
    if (color != null) paint.setColor(color);
    switch (op.optString("o")) {
      case "fill":
        if (rect == null || color == null) return;
        float[] corners = radii(op, "radii");
        if (corners == null) canvas.drawRect(rect, paint);
        else canvas.drawPath(path(rect, corners), paint);
        return;
      case "ring":
        {
          RectF inner = box(op, "inner");
          if (rect == null || inner == null || color == null) return;
          Path ring = path(rect, radii(op, "radii"));
          ring.addPath(path(inner, radii(op, "innerRadii")));
          ring.setFillType(Path.FillType.EVEN_ODD);
          canvas.drawPath(ring, paint);
          return;
        }
      case "poly":
        {
          Path points = points(op);
          if (points == null || color == null) return;
          points.close();
          canvas.drawPath(points, paint);
          return;
        }
      case "stroke":
        {
          Path points = points(op);
          if (points == null || color == null) return;
          float[] dash = numbers(op, "dash");
          paint.setStyle(Paint.Style.STROKE);
          paint.setStrokeWidth((float) op.optDouble("width", 1));
          paint.setStrokeCap(op.optBoolean("round") ? Paint.Cap.ROUND : Paint.Cap.BUTT);
          paint.setStrokeJoin(Paint.Join.MITER);
          if (dash.length == 2 && dash[0] >= 0 && dash[1] >= 0 && dash[0] + dash[1] > 0)
            paint.setPathEffect(new DashPathEffect(dash, 0));
          canvas.drawPath(points, paint);
          return;
        }
      case "text":
        if (color != null) text(canvas, op, color);
        return;
      case "image":
        {
          Bitmap image = images.get(op.optString("image"));
          if (image == null || rect == null || rect.isEmpty()) return;
          paint.setFilterBitmap(!op.optBoolean("pixelated"));
          canvas.drawBitmap(image, null, rect, paint);
          return;
        }
      case "tiles":
        if (rect != null) tiles(canvas, op, rect);
        return;
      case "gradient":
        if (rect != null) gradient(canvas, op, rect);
        return;
      case "shadow":
        if (rect != null && color != null) shadow(canvas, op, rect, color, scale);
        return;
      default:
        // One this host does not know
    }
  }

  private void text(Canvas canvas, JSONObject op, int color) {
    SurfaceFonts.Font font = fonts.font(op.optJSONObject("font"));
    font.paint.setColor(color);
    if (font.small != null) font.small.setColor(color);
    boolean rtl = op.optBoolean("rtl");
    float letters = (float) op.optDouble("letterSpacing", 0);
    float x = (float) op.optDouble("x", 0), y = (float) op.optDouble("y", 0);
    // Each word where the sum of those before puts it, as they were measured; from the right, the
    // first word is last
    String[] words = op.optString("text").split(" ", -1);
    float space =
        words.length > 1
            ? font.width(" ", false) + letters + (float) op.optDouble("wordSpacing", 0)
            : 0;
    for (int i = 0; i < words.length; ++i) {
      String word = words[rtl ? words.length - 1 - i : i];
      if (!word.isEmpty()) x += font.run(canvas, word, x, y, rtl, letters);
      x += space;
    }
  }

  private void tiles(Canvas canvas, JSONObject op, RectF rect) {
    Bitmap image = images.get(op.optString("image"));
    RectF tile = box(op, "tile");
    float[] step = numbers(op, "step"), count = numbers(op, "count");
    if (image == null || tile == null || tile.isEmpty() || step.length != 2 || count.length != 2)
      return;
    paint.setFilterBitmap(!op.optBoolean("pixelated"));
    canvas.save();
    canvas.clipRect(rect);
    double total = (double) count[0] * count[1];
    if (total > 64
        && Math.abs(step[0] - tile.width()) < 0.01
        && Math.abs(step[1] - tile.height()) < 0.01) {
      BitmapShader shader = new BitmapShader(image, Shader.TileMode.REPEAT, Shader.TileMode.REPEAT);
      Matrix matrix = new Matrix();
      matrix.setScale(tile.width() / image.getWidth(), tile.height() / image.getHeight());
      matrix.postTranslate(tile.left, tile.top);
      shader.setLocalMatrix(matrix);
      paint.setShader(shader);
      canvas.drawRect(rect, paint);
    } else if (total > 0 && total <= MAX_TILES)
      for (int row = 0; row < count[1]; ++row)
        for (int column = 0; column < count[0]; ++column) {
          RectF one = new RectF(tile);
          one.offset(column * step[0], row * step[1]);
          canvas.drawBitmap(image, null, one, paint);
        }
    canvas.restore();
  }

  private void gradient(Canvas canvas, JSONObject op, RectF rect) {
    JSONArray stops = op.optJSONArray("stops");
    int count = stops == null ? 0 : stops.length();
    int[] colors = new int[count];
    float[] positions = new float[count];
    for (int i = 0; i < count; ++i) {
      JSONArray stop = stops.optJSONArray(i);
      Integer color = stop == null ? null : color(stop.optJSONArray(1));
      if (color == null) return;
      colors[i] = color;
      positions[i] = (float) stop.optDouble(0, 0);
    }
    if (count < 2) return;
    float[] line = numbers(op, "line"), ellipse = numbers(op, "ellipse");
    if (line.length == 4)
      paint.setShader(
          new LinearGradient(
              line[0], line[1], line[2], line[3], colors, positions, Shader.TileMode.CLAMP));
    else if (ellipse.length == 4 && ellipse[2] > 0 && ellipse[3] > 0) {
      RadialGradient shader =
          new RadialGradient(0, 0, ellipse[2], colors, positions, Shader.TileMode.CLAMP);
      Matrix matrix = new Matrix();
      matrix.setScale(1, ellipse[3] / ellipse[2]);
      matrix.postTranslate(ellipse[0], ellipse[1]);
      shader.setLocalMatrix(matrix);
      paint.setShader(shader);
    } else return;
    paint.setColor(Color.BLACK);
    paint.setDither(true);
    canvas.drawRect(rect, paint);
  }

  /** Outside `hole`, or with `inset`, inside it. */
  private void shadow(Canvas canvas, JSONObject op, RectF rect, int color, float scale) {
    RectF hole = box(op, "hole");
    if (hole == null) return;
    boolean inset = op.optBoolean("inset");
    float blur = (float) Math.max(0, op.optDouble("blur", 0)), reach = blur * 1.5f + 1;
    RectF outer = new RectF(inset ? hole : rect);
    if (!inset) outer.inset(-reach, -reach);
    if (outer.isEmpty()) return;
    float[] radii = radii(op, "radii");
    canvas.save();
    Path inside = path(hole, radii(op, "holeRadii"));
    if (inset) canvas.clipPath(inside);
    else canvas.clipOutPath(inside);
    if (blur == 0) {
      canvas.drawPath(inset ? around(rect, radii, hole) : path(rect, radii), paint);
      canvas.restore();
      return;
    }
    // Blurred in an image of its own, kept for the next frames; a wide blur has no details
    double size = Math.min(scale, 200 / blur);
    size = Math.min(size, Math.sqrt(MAX_SHADOW_PIXELS / outer.width() / outer.height()));
    int width = (int) Math.ceil(outer.width() * size),
        height = (int) Math.ceil(outer.height() * size);
    if (width > 0 && height > 0 && (double) width * height <= 2 * MAX_SHADOW_PIXELS) {
      rect.offset(-outer.left, -outer.top);
      String key =
          rect.toShortString()
              + outer.width()
              + "x"
              + outer.height()
              + Arrays.toString(radii)
              + blur
              + inset
              + size;
      Bitmap mask = shadows.get(key);
      if (mask == null) {
        mask = Bitmap.createBitmap(width, height, Bitmap.Config.ALPHA_8);
        Paint black = new Paint(Paint.ANTI_ALIAS_FLAG);
        // Android's radius of a blur whose deviation is half of CSS's
        double radius = (blur * size / 2 - 0.5) / 0.57735;
        if (radius > 0)
          black.setMaskFilter(new BlurMaskFilter((float) radius, BlurMaskFilter.Blur.NORMAL));
        Path shape = path(rect, radii);
        if (inset) {
          RectF room = new RectF(0, 0, outer.width(), outer.height());
          room.inset(-2 * reach, -2 * reach);
          shape = around(rect, radii, room);
        }
        Matrix matrix = new Matrix();
        matrix.setScale((float) size, (float) size);
        shape.transform(matrix);
        new Canvas(mask).drawPath(shape, black);
        if (shadows.size() > 64) shadows.clear();
        shadows.put(key, mask);
      }
      paint.setFilterBitmap(true);
      canvas.drawBitmap(
          mask,
          null,
          new RectF(
              outer.left,
              outer.top,
              outer.left + (float) (width / size),
              outer.top + (float) (height / size)),
          paint);
    }
    canvas.restore();
  }

  /** All of `room` and more, but a box. */
  private static Path around(RectF rect, float[] radii, RectF room) {
    RectF all = new RectF(room);
    all.union(rect);
    all.inset(-1, -1);
    Path path = path(rect, radii);
    path.addRect(all, Path.Direction.CW);
    path.setFillType(Path.FillType.EVEN_ODD);
    return path;
  }

  private static Path path(RectF rect, float[] radii) {
    Path path = new Path();
    if (radii == null) path.addRect(rect, Path.Direction.CW);
    else path.addRoundRect(rect, radii, Path.Direction.CW);
    return path;
  }

  private static Path points(JSONObject op) {
    float[] points = numbers(op, "points");
    if (points.length < 4) return null;
    Path path = new Path();
    path.moveTo(points[0], points[1]);
    for (int i = 2; i + 1 < points.length; i += 2) path.lineTo(points[i], points[i + 1]);
    return path;
  }

  static float[] numbers(JSONObject op, String name) {
    JSONArray values = op.optJSONArray(name);
    float[] numbers = new float[values == null ? 0 : values.length()];
    for (int i = 0; i < numbers.length; ++i) numbers[i] = (float) values.optDouble(i, 0);
    return numbers;
  }

  /** A box as [x, y, width, height]. */
  static RectF box(JSONObject op, String name) {
    float[] n = numbers(op, name);
    if (n.length != 4) return null;
    return new RectF(n[0], n[1], n[0] + Math.max(0, n[2]), n[1] + Math.max(0, n[3]));
  }

  private static float[] radii(JSONObject op, String name) {
    float[] radii = numbers(op, name);
    return radii.length == 8 ? radii : null;
  }

  static Integer color(JSONArray color) {
    if (color == null || color.length() != 4) return null;
    return Color.argb(
        channel(color.optDouble(3) * 255),
        channel(color.optDouble(0)),
        channel(color.optDouble(1)),
        channel(color.optDouble(2)));
  }

  private static int channel(double value) {
    return (int) Math.round(Math.max(0, Math.min(255, value)));
  }

  /** Where an input method composes: the caret of the field that has the focus. */
  static RectF caret(JSONArray ops) {
    for (int i = 0; ops != null && i < ops.length(); ++i) {
      JSONObject op = ops.optJSONObject(i);
      if (op != null && op.optBoolean("caret")) return box(op, "rect");
    }
    return null;
  }
}
