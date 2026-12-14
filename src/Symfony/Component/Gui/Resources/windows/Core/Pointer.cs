using System;
using System.Collections.Generic;

namespace GuiHost.Core;

/// <summary>
/// What the mouse does on one canvas, as <see cref="PointerMessage"/>s (HOSTS.md, The mouse on a canvas): positions in
/// the canvas's units turned to cells, a move sent only when its cell changes, the button held, and a wheel's deltas
/// added up into whole rows and columns. Given the point too, on a surface, it is sent with the cell, and a move when
/// it changes. Node is left 0 for the caller to set.
/// </summary>
public sealed class PointerTracker
{
    /// <summary>A notch of a mouse wheel, in the units of Windows' wheel deltas (WHEEL_DELTA): one row, or one column.</summary>
    public const int Notch = 120;

    /// <summary>The buttons held, in the order they were pressed.</summary>
    private readonly List<string> held = new();
    private (int Row, int Column)? last;
    private (double X, double Y)? lastPoint;
    private int rowsLeft;
    private int columnsLeft;

    /// <summary>The button held, the last one of several, pressed on the canvas and not released yet: its moves and release are the canvas's.</summary>
    public string? Held => held.Count > 0 ? held[^1] : null;

    /// <summary>Whether a button was pressed on the canvas and not released yet.</summary>
    public bool Holds(string button) => held.Contains(button);

    /// <summary>The cell under a point: its position divided by the cell's size, rounded down, also when negative.</summary>
    public static (int Row, int Column) Cell(double x, double y, double cellWidth, double cellHeight) =>
        ((int)Math.Floor(y / cellHeight), (int)Math.Floor(x / cellWidth));

    /// <summary>The modifier ids held, in the protocol's order.</summary>
    public static IReadOnlyList<string> Modifiers(bool ctrl, bool shift, bool alt, bool super)
    {
        var ids = new List<string>(4);
        if (ctrl)
        {
            ids.Add("ctrl");
        }

        if (shift)
        {
            ids.Add("shift");
        }

        if (alt)
        {
            ids.Add("alt");
        }

        if (super)
        {
            ids.Add("super");
        }

        return ids;
    }

    public PointerMessage Press(string button, (int Row, int Column) cell, IReadOnlyList<string> modifiers, (double X, double Y)? point = null)
    {
        held.Remove(button);
        held.Add(button);
        last = cell;
        lastPoint = point;
        return At(new PointerMessage(0, "press", cell.Row, cell.Column, button, modifiers), point);
    }

    public PointerMessage Release(string button, (int Row, int Column) cell, IReadOnlyList<string> modifiers, (double X, double Y)? point = null)
    {
        held.Remove(button);
        last = cell;
        lastPoint = point;
        return At(new PointerMessage(0, "release", cell.Row, cell.Column, button, modifiers), point);
    }

    /// <summary>A move to a cell, or a point: null when it is the one last sent.</summary>
    public PointerMessage? Move((int Row, int Column) cell, IReadOnlyList<string> modifiers, (double X, double Y)? point = null)
    {
        if (last == cell && lastPoint == point)
        {
            return null;
        }

        last = cell;
        lastPoint = point;
        return At(new PointerMessage(0, "move", cell.Row, cell.Column, Held, modifiers), point);
    }

    /// <summary>The pointer left the canvas: at the cell last sent, when no button is held and one was sent.</summary>
    public PointerMessage? Leave(IReadOnlyList<string> modifiers)
    {
        if (held.Count > 0 || last is not { } cell)
        {
            return null;
        }

        var point = lastPoint;
        last = null;
        lastPoint = null;
        return At(new PointerMessage(0, "leave", cell.Row, cell.Column, null, modifiers), point);
    }

    /// <summary>
    /// A wheel turned over a surface, by the same deltas as <see cref="Wheel"/>: the DIPs to scroll by, as they come.
    /// <paramref name="notch"/>: those of a notch, see <see cref="SurfaceNotch"/>. Null for none.
    /// </summary>
    public static PointerMessage? Scroll((int Row, int Column) cell, (double X, double Y) point, int up, int right, double notch, IReadOnlyList<string> modifiers) =>
        up == 0 && right == 0 ? null : At(new PointerMessage(0, "wheel", cell.Row, cell.Column, null, modifiers, 0, 0), point) with { Dx = right * notch / Notch, Dy = -up * notch / Notch };

    /// <summary>A notch over a surface, in DIPs, as browsers have it: 100 for the 3 lines Windows is set to at first, or the surface's height for a page (-1).</summary>
    public static double SurfaceNotch(int lines, double page) => lines < 0 ? page : lines * 100.0 / 3;

    private static PointerMessage At(PointerMessage message, (double X, double Y)? point) =>
        point is { } p ? message with { X = p.X, Y = p.Y } : message;

    /// <summary>
    /// A wheel turned at a cell, by Windows' deltas: <paramref name="up"/> (WM_MOUSEWHEEL, positive away from the
    /// user: up) and <paramref name="right"/> (WM_MOUSEHWHEEL, positive right). A notch (120) is a row or a column;
    /// what a precise wheel or a touchpad sends in parts is added up, the rest kept for the next delta, dropped when
    /// one goes the other way. Null until they make a whole row or column.
    /// </summary>
    public PointerMessage? Wheel((int Row, int Column) cell, int up, int right, IReadOnlyList<string> modifiers)
    {
        var rows = Add(ref rowsLeft, -up);
        var columns = Add(ref columnsLeft, right);
        if (rows == 0 && columns == 0)
        {
            return null;
        }

        return new PointerMessage(0, "wheel", cell.Row, cell.Column, null, modifiers, rows, columns);
    }

    private static int Add(ref int left, int delta)
    {
        if (delta == 0)
        {
            return 0;
        }

        if (Math.Sign(delta) != Math.Sign(left))
        {
            left = 0;
        }

        left += delta;
        var whole = left / Notch;
        left -= whole * Notch;
        return whole;
    }
}
