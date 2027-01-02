using System;
using System.Globalization;
using System.Text.Json.Nodes;
using System.Windows;
using System.Windows.Automation.Peers;
using System.Windows.Input;
using System.Windows.Media;
using GuiHost.Core;

namespace GuiHost;

/// <summary>
/// The surface kind: the drawing operations of the application, in DIPs, in all the room it has. The keyboard, the
/// input methods and the mouse are a canvas's, but the mouse in points and the wheel in DIPs to scroll by.
/// </summary>
public sealed class SurfaceView : CanvasView
{
    private readonly Surfaces surfaces;
    private JsonArray ops = new();

    public SurfaceView(CellMetrics cell, Theme theme, Func<string, bool> isShortcut, Surfaces surfaces)
        : base(cell, theme, isShortcut)
    {
        this.surfaces = surfaces;
        // The application puts its lines on pixels itself
        SnapsToDevicePixels = false;
        TextOptions.SetTextFormattingMode(this, TextFormattingMode.Ideal);
        RenderOptions.SetBitmapScalingMode(this, BitmapScalingMode.HighQuality);
    }

    public override string Text => DrawingOp.Text(ops);

    public void Update(JsonArray? drawn)
    {
        ops = drawn ?? new JsonArray();
        // The caret moved: the TextBox the input method composes in goes with it
        InvalidateArrange();
        InvalidateVisual();
    }

    /// <summary>The caret drawn, else the corner.</summary>
    protected override Rect PreeditBox =>
        DrawingOp.Caret(ops) is { } box ? new Rect(Math.Clamp(box[0], -1e6, 1e6), Math.Clamp(box[1], -1e6, 1e6), 1, Math.Clamp(box[3], 1, 1000)) : new Rect(0, 0, 1, 16);

    /// <summary>The room its parent has, and no more.</summary>
    protected override Size MeasureOverride(Size available)
    {
        Entry.Measure(new Size(double.PositiveInfinity, double.PositiveInfinity));
        return new Size(0, 0);
    }

    protected override void OnRender(DrawingContext context)
    {
        context.DrawRectangle(Background ?? Brushes.Transparent, null, new Rect(RenderSize));
        var dpi = VisualTreeHelper.GetDpi(this);
        surfaces.Draw(context, ops, dpi.DpiScaleX);
        if (Preedit.Length > 0)
        {
            var box = PreeditBox;
            var formatted = new FormattedText(Preedit, CultureInfo.CurrentUICulture, FlowDirection.LeftToRight, new Typeface(SystemFonts.MessageFontFamily, FontStyles.Normal, FontWeights.Normal, FontStretches.Normal), Math.Clamp(box.Height * 0.75, 8, 500), Theme.Text, dpi.PixelsPerDip);
            formatted.SetTextDecorations(TextDecorations.Underline);
            context.DrawRectangle(Theme.Surface, null, new Rect(box.X, box.Y, formatted.WidthIncludingTrailingWhitespace, Math.Max(box.Height, formatted.Height)));
            context.DrawText(formatted, box.TopLeft);
        }
    }

    protected override void OnDpiChanged(DpiScale before, DpiScale after)
    {
        base.OnDpiChanged(before, after);
        // Shadows are made in pixels
        InvalidateVisual();
    }

    protected override (double X, double Y)? PointOf(Point at) => (Math.Round(at.X, 3), Math.Round(at.Y, 3));

    protected override PointerMessage? Scrolled(Point at, int up, int right) =>
        PointerTracker.Scroll(
            CellAt(at), PointOf(at)!.Value, up, right,
            right != 0 ? PointerTracker.SurfaceNotch(3, 0) : PointerTracker.SurfaceNotch(SystemParameters.WheelScrollLines, ActualHeight), PointerModifiers());

    /// <summary>A wheel turned over a control placed over the surface, which had no use for it.</summary>
    public void Bubbled(MouseWheelEventArgs e) => OnMouseWheel(e);

    protected override AutomationPeer OnCreateAutomationPeer() => new Peer(this);

    private sealed class Peer(SurfaceView view) : FrameworkElementAutomationPeer(view)
    {
        protected override AutomationControlType GetAutomationControlTypeCore() => AutomationControlType.Document;

        protected override string GetClassNameCore() => nameof(SurfaceView);

        protected override string GetNameCore() => view.Text;
    }
}
