package org.symfony.gui;

import android.graphics.*;
import android.graphics.drawable.Drawable;

/**
 * The box of a control in a document: those of the platform are made for a finger, and have no room
 * in one.
 */
final class PlainDrawable extends Drawable {
  enum Kind {
    FIELD,
    BUTTON,
    POPUP,
    CHECK,
    RADIO
  }

  private final Kind kind;
  private final float density;
  private final boolean dark;
  private final Paint paint = new Paint(Paint.ANTI_ALIAS_FLAG);

  PlainDrawable(Kind kind, float density, boolean dark) {
    this.kind = kind;
    this.density = density;
    this.dark = dark;
  }

  private boolean has(int state) {
    for (int one : getState()) if (one == state) return true;
    return false;
  }

  @Override
  public void draw(Canvas canvas) {
    RectF box = new RectF(getBounds());
    boolean focused = has(android.R.attr.state_focused), enabled = has(android.R.attr.state_enabled);
    int accent = dark ? 0xff8ab4f8 : 0xff1a73e8,
        border = focused ? accent : dark ? 0xff8a8a8e : 0xff767676,
        ground = dark ? 0xff2c2c2e : 0xffffffff;
    boolean chosen = has(android.R.attr.state_checked);
    if (kind == Kind.BUTTON || kind == Kind.POPUP)
      ground =
          has(android.R.attr.state_pressed)
              ? (dark ? 0xff5a5a5e : 0xffd0d0d4)
              : dark ? 0xff3a3a3c : 0xffefeff0;
    if (kind == Kind.CHECK || kind == Kind.RADIO) {
      float side = Math.min(box.width(), box.height());
      box.set(
          box.centerX() - side / 2,
          box.centerY() - side / 2,
          box.centerX() + side / 2,
          box.centerY() + side / 2);
      if (chosen && kind == Kind.CHECK) ground = border = accent;
      else if (chosen) border = accent;
    }
    float line = focused ? 2 * density : density;
    box.inset(line / 2, line / 2);
    float radius =
        kind == Kind.RADIO ? box.width() / 2 : (kind == Kind.CHECK ? 2 : 4) * density;
    paint.setStyle(Paint.Style.FILL);
    paint.setColor(faded(ground, enabled));
    canvas.drawRoundRect(box, radius, radius, paint);
    paint.setStyle(Paint.Style.STROKE);
    paint.setStrokeWidth(line);
    paint.setColor(faded(border, enabled));
    canvas.drawRoundRect(box, radius, radius, paint);
    if (kind == Kind.RADIO && chosen) {
      paint.setStyle(Paint.Style.FILL);
      canvas.drawCircle(box.centerX(), box.centerY(), box.width() * 0.27f, paint);
    } else if (kind == Kind.CHECK && chosen) {
      paint.setColor(dark ? 0xff202124 : 0xffffffff);
      paint.setStrokeWidth(box.width() * 0.16f);
      Path mark = new Path();
      mark.moveTo(box.left + box.width() * 0.2f, box.top + box.height() * 0.52f);
      mark.lineTo(box.left + box.width() * 0.42f, box.top + box.height() * 0.74f);
      mark.lineTo(box.left + box.width() * 0.82f, box.top + box.height() * 0.28f);
      canvas.drawPath(mark, paint);
    } else if (kind == Kind.POPUP) {
      float x = box.right - 10 * density, y = box.centerY();
      paint.setStrokeWidth(1.5f * density);
      paint.setColor(faded(dark ? 0xffffffff : 0xff3c4043, enabled));
      Path chevron = new Path();
      chevron.moveTo(x - 3.5f * density, y - 1.75f * density);
      chevron.lineTo(x, y + 1.75f * density);
      chevron.lineTo(x + 3.5f * density, y - 1.75f * density);
      canvas.drawPath(chevron, paint);
    }
  }

  private static int faded(int color, boolean enabled) {
    return enabled ? color : color & 0xffffff | 0x66000000;
  }

  @Override
  public boolean isStateful() {
    return true;
  }

  @Override
  protected boolean onStateChange(int[] state) {
    invalidateSelf();
    return true;
  }

  @Override
  public void setAlpha(int alpha) {}

  @Override
  public void setColorFilter(ColorFilter filter) {}

  @Override
  public int getOpacity() {
    return PixelFormat.TRANSLUCENT;
  }
}
