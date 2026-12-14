using System;
using System.Collections.Generic;
using System.Globalization;
using System.IO;
using System.Linq;
using System.Text.Json.Nodes;
using System.Windows;
using System.Windows.Media;
using System.Windows.Media.Imaging;
using GuiHost.Core;

namespace GuiHost;

/// <summary>
/// The drawing of a surface: the operations of the application ($defs.drawing in contract/protocol.json), in DIPs.
/// What measure answers comes from here too, so that a text is as wide drawn as laid out.
/// </summary>
public sealed class Surfaces
{
    private const int MaxTexts = 20000;
    private const int MaxShadows = 64;
    private const int MaxTiles = 65536;
    private const long MaxImagePixels = 100_000_000;

    private readonly Dictionary<string, Image> images = new();
    private readonly Dictionary<(string Font, string Text, bool Rtl, Color Color), FormattedText> texts = new();
    private readonly Dictionary<(string Font, string Text), double> widths = new();
    private readonly Dictionary<string, Font> fonts = new();
    private readonly Dictionary<string, BitmapSource> shadows = new();
    private readonly NumberSubstitution digits = new(NumberCultureSource.User, null, NumberSubstitutionMethod.European);

    private sealed record Font(string Key, Typeface Typeface, double Size, bool SmallCaps);

    private sealed class Image(byte[] bytes)
    {
        private BitmapSource? source;
        private bool failed;

        /// <summary>Decoded when first drawn; null when Windows cannot.</summary>
        public BitmapSource? Source
        {
            get
            {
                if (source is null && !failed)
                {
                    failed = true;
                    try
                    {
                        // Its size first, from its header
                        var header = BitmapDecoder.Create(new MemoryStream(bytes), BitmapCreateOptions.DelayCreation | BitmapCreateOptions.IgnoreColorProfile, BitmapCacheOption.None).Frames[0];
                        if ((long)header.PixelWidth * header.PixelHeight <= MaxImagePixels)
                        {
                            var frame = BitmapDecoder.Create(new MemoryStream(bytes), BitmapCreateOptions.IgnoreColorProfile, BitmapCacheOption.OnLoad).Frames[0];
                            frame.Freeze();
                            source = frame;
                            failed = false;
                        }
                    }
                    catch (Exception exception) when (exception is NotSupportedException or FileFormatException or ArgumentException or OverflowException or InvalidOperationException or IOException or System.Runtime.InteropServices.COMException)
                    {
                        // No codec for it, or a broken one
                    }
                }

                return source;
            }
        }
    }

    /// <summary>An image the surfaces draw; null: they draw it no more.</summary>
    public void Resource(string id, string? data)
    {
        images.Remove(id);
        if (data is null)
        {
            return;
        }

        try
        {
            images[id] = new Image(Convert.FromBase64String(data));
        }
        catch (FormatException)
        {
        }
    }

    public MetricsMessage Measure(MeasureMessage message)
    {
        var font = FontOf(message.Font);
        // Line spacing is the height of a line, with its gap; what a glyph typeface has, that of its cells
        double ascent, height, capitals;
        if (font.Typeface.TryGetGlyphTypeface(out var glyphs))
        {
            (ascent, height, capitals) = (glyphs.Baseline * font.Size, glyphs.Height * font.Size, glyphs.CapsHeight * font.Size);
        }
        else
        {
            var capital = Format(font, "H", false, Colors.Black);
            (ascent, height, capitals) = (capital.Baseline, capital.Height, font.Typeface.CapsHeight * font.Size);
        }

        var gap = Math.Max(0, font.Typeface.FontFamily.LineSpacing * font.Size - height);
        return new MetricsMessage(message.Id, Round(ascent), Round(Math.Max(0, height - ascent)), Round(gap), Round(capitals), message.Texts.Select(text => Round(Width(font, text))).ToList());
    }

    /// <summary>The families and the size of a font, for the native controls over a surface.</summary>
    public (Typeface Typeface, double Size) ControlFont(JsonObject font)
    {
        var known = FontOf(font);
        return (known.Typeface, known.Size);
    }

    /// <summary>Draws; <paramref name="scale"/>: the device pixels in a DIP.</summary>
    public void Draw(DrawingContext context, JsonArray ops, double scale)
    {
        var opened = 0;
        foreach (var op in ops.OfType<JsonObject>())
        {
            switch (DrawingOp.String(op, "o"))
            {
                case "fill":
                    if (DrawingOp.Box(op, "rect") is { } filled && BrushOf(op) is { } fill)
                    {
                        if (DrawingOp.Numbers(op, "radii", 8) is { } radii)
                        {
                            context.DrawGeometry(fill, null, Shape(FillRule.Nonzero, (filled, radii)));
                        }
                        else
                        {
                            context.DrawRectangle(fill, null, RectOf(filled));
                        }
                    }

                    break;
                case "ring":
                    if (DrawingOp.Box(op, "rect") is { } outer && DrawingOp.Box(op, "inner") is { } inner && BrushOf(op) is { } ring)
                    {
                        context.DrawGeometry(ring, null, Shape(FillRule.EvenOdd, (outer, DrawingOp.Numbers(op, "radii", 8)), (inner, DrawingOp.Numbers(op, "innerRadii", 8))));
                    }

                    break;
                case "poly":
                    if (DrawingOp.Numbers(op, "points", -1) is { } corners && BrushOf(op) is { } inside)
                    {
                        context.DrawGeometry(inside, null, Path(corners, true));
                    }

                    break;
                case "stroke":
                    Stroke(context, op);
                    break;
                case "text":
                    Text(context, op);
                    break;
                case "image":
                    if (DrawingOp.Box(op, "rect") is { } box && ImageOf(op) is { } image)
                    {
                        Paint(context, op, drawing => drawing.DrawImage(image, RectOf(box)));
                    }

                    break;
                case "tiles":
                    Tiles(context, op);
                    break;
                case "gradient":
                    Gradient(context, op);
                    break;
                case "shadow":
                    Shadow(context, op, scale);
                    break;
                case "clip":
                    var clip = DrawingOp.Box(op, "rect");
                    context.PushClip(clip is null ? new RectangleGeometry(Rect.Empty) : DrawingOp.Numbers(op, "radii", 8) is { } round ? Shape(FillRule.Nonzero, (clip, round)) : new RectangleGeometry(RectOf(clip)));
                    opened++;
                    break;
                case "transform":
                    var matrix = DrawingOp.Numbers(op, "matrix", 6) is { } m ? new Matrix(m[0], m[1], m[2], m[3], m[4], m[5]) : Matrix.Identity;
                    if (Math.Abs(matrix.Determinant) < 1e-9)
                    {
                        // Flat: nothing is seen
                        context.PushClip(new RectangleGeometry(Rect.Empty));
                    }
                    else
                    {
                        context.PushTransform(new MatrixTransform(matrix));
                    }

                    opened++;
                    break;
                case "opacity":
                    context.PushOpacity(Math.Clamp(DrawingOp.Number(op, "opacity", 1), 0, 1));
                    opened++;
                    break;
                case "pop" when opened > 0:
                    context.Pop();
                    opened--;
                    break;
            }
        }

        for (; opened > 0; opened--)
        {
            context.Pop();
        }
    }

    private static double Round(double value) => Math.Round(value, 4);

    private static Rect RectOf(double[] box) => new(box[0], box[1], box[2], box[3]);

    private static Color? ColorOf(JsonNode? node) => DrawingOp.Color(node) is var (a, r, g, b) ? Color.FromArgb(a, r, g, b) : null;

    private static Brush? BrushOf(JsonObject op)
    {
        if (ColorOf(op["color"]) is not { } color)
        {
            return null;
        }

        var brush = new SolidColorBrush(color);
        brush.Freeze();
        return brush;
    }

    // ---- Shapes

    /// <summary>Boxes with rounded corners, or with sharp ones for null.</summary>
    private static Geometry Shape(FillRule rule, params (double[] Box, double[]? Radii)[] boxes)
    {
        const double k = 1 - 0.55228475;
        var shape = new StreamGeometry { FillRule = rule };
        using (var draw = shape.Open())
        {
            foreach (var (b, radii) in boxes)
            {
                var (left, top, right, bottom) = (b[0], b[1], b[0] + b[2], b[1] + b[3]);
                var r = radii ?? new double[8];
                void Corner(double x1, double y1, double x2, double y2, double x3, double y3)
                {
                    if (radii is not null)
                    {
                        draw.BezierTo(new Point(x1, y1), new Point(x2, y2), new Point(x3, y3), true, false);
                    }
                }

                draw.BeginFigure(new Point(left + r[0], top), true, true);
                draw.LineTo(new Point(right - r[2], top), true, false);
                Corner(right - r[2] * k, top, right, top + r[3] * k, right, top + r[3]);
                draw.LineTo(new Point(right, bottom - r[5]), true, false);
                Corner(right, bottom - r[5] * k, right - r[4] * k, bottom, right - r[4], bottom);
                draw.LineTo(new Point(left + r[6], bottom), true, false);
                Corner(left + r[6] * k, bottom, left, bottom - r[7] * k, left, bottom - r[7]);
                draw.LineTo(new Point(left, top + r[1]), true, false);
                Corner(left, top + r[1] * k, left + r[0] * k, top, left + r[0], top);
            }
        }

        shape.Freeze();
        return shape;
    }

    private static Geometry Path(double[] points, bool closed)
    {
        var shape = new StreamGeometry { FillRule = FillRule.Nonzero };
        using (var draw = shape.Open())
        {
            draw.BeginFigure(new Point(points[0], points[1]), closed, closed);
            for (var i = 2; i + 1 < points.Length; i += 2)
            {
                draw.LineTo(new Point(points[i], points[i + 1]), true, false);
            }
        }

        shape.Freeze();
        return shape;
    }

    private static void Stroke(DrawingContext context, JsonObject op)
    {
        var width = DrawingOp.Number(op, "width", 1);
        if (width <= 0 || DrawingOp.Numbers(op, "points", -1) is not { } points || BrushOf(op) is not { } brush)
        {
            return;
        }

        var cap = DrawingOp.Flag(op, "round") ? PenLineCap.Round : PenLineCap.Flat;
        var pen = new Pen(brush, width) { StartLineCap = cap, EndLineCap = cap, DashCap = cap };
        if (DrawingOp.Numbers(op, "dash", 2) is { } dash && dash[0] >= 0 && dash[1] >= 0 && dash[0] + dash[1] > 0)
        {
            // In widths of the line
            pen.DashStyle = new DashStyle(new[] { dash[0] / width, dash[1] / width }, 0);
        }

        pen.Freeze();
        context.DrawGeometry(null, pen, Path(points, false));
    }

    private static void Gradient(DrawingContext context, JsonObject op)
    {
        if (DrawingOp.Box(op, "rect") is not { } box || op["stops"] is not JsonArray stops)
        {
            return;
        }

        var colors = new GradientStopCollection();
        foreach (var stop in stops.OfType<JsonArray>().Where(s => s.Count == 2))
        {
            if (stop[0] is JsonValue v && v.TryGetValue<double>(out var at) && double.IsFinite(at) && ColorOf(stop[1]) is { } color)
            {
                colors.Add(new GradientStop(color, at));
            }
        }

        GradientBrush brush;
        if (DrawingOp.Numbers(op, "line", 4) is { } line)
        {
            brush = new LinearGradientBrush(colors, new Point(line[0], line[1]), new Point(line[2], line[3]));
        }
        else if (DrawingOp.Numbers(op, "ellipse", 4) is { } ellipse && ellipse[2] > 0 && ellipse[3] > 0)
        {
            var center = new Point(ellipse[0], ellipse[1]);
            brush = new RadialGradientBrush(colors) { Center = center, GradientOrigin = center, RadiusX = ellipse[2], RadiusY = ellipse[3] };
        }
        else
        {
            return;
        }

        brush.MappingMode = BrushMappingMode.Absolute;
        brush.SpreadMethod = GradientSpreadMethod.Pad;
        brush.Freeze();
        context.DrawRectangle(brush, null, RectOf(box));
    }

    /// <summary>Outside of hole, or with inset, inside it.</summary>
    private void Shadow(DrawingContext context, JsonObject op, double scale)
    {
        if (DrawingOp.Box(op, "rect") is not { } box || DrawingOp.Box(op, "hole") is not { } hole || ColorOf(op["color"]) is not { } color)
        {
            return;
        }

        var radii = DrawingOp.Numbers(op, "radii", 8);
        var inset = DrawingOp.Flag(op, "inset");
        var blur = Math.Max(0, DrawingOp.Number(op, "blur", 0));
        var reach = blur * 1.5 + 1;
        var outer = inset ? hole : new[] { box[0] - reach, box[1] - reach, box[2] + 2 * reach, box[3] + 2 * reach };
        // Blurred, it is as good with fewer pixels
        while (scale > 0.01 && outer[2] * scale * (outer[3] * scale) > ShadowMask.MaxPixels)
        {
            scale /= 2;
        }

        var (wide, high) = (Math.Ceiling(outer[2] * scale), Math.Ceiling(outer[3] * scale));
        if (!(wide >= 1 && high >= 1 && wide <= 32000 && high <= 32000 && wide * high <= ShadowMask.MaxPixels))
        {
            return;
        }

        var place = new[] { (box[0] - outer[0]) * scale, (box[1] - outer[1]) * scale, box[2] * scale, box[3] * scale };
        var corners = radii?.Select(r => r * scale).ToArray();
        var key = string.Join(" ", place.Concat(new[] { wide, high, blur * scale }).Concat(corners ?? Array.Empty<double>()).Select(v => v.ToString("0.###", CultureInfo.InvariantCulture))) + color + inset;
        if (!shadows.TryGetValue(key, out var image))
        {
            // CSS: a Gaussian whose deviation is half the blur
            if (ShadowMask.Create((int)wide, (int)high, place, corners, blur * scale / 2, inset) is not { } mask)
            {
                return;
            }

            image = Tinted(mask, (int)wide, (int)high, color);
            if (shadows.Count >= MaxShadows)
            {
                shadows.Clear();
            }

            shadows[key] = image;
        }

        var holeRadii = DrawingOp.Numbers(op, "holeRadii", 8);
        if (inset)
        {
            context.PushClip(Shape(FillRule.Nonzero, (hole, holeRadii)));
        }
        else
        {
            var left = Math.Min(outer[0], hole[0]) - 1;
            var top = Math.Min(outer[1], hole[1]) - 1;
            var all = new[] { left, top, Math.Max(outer[0] + outer[2], hole[0] + hole[2]) + 1 - left, Math.Max(outer[1] + outer[3], hole[1] + hole[3]) + 1 - top };
            context.PushClip(Shape(FillRule.EvenOdd, (all, null), (hole, holeRadii)));
        }

        context.DrawImage(image, new Rect(outer[0], outer[1], wide / scale, high / scale));
        context.Pop();
    }

    private static BitmapSource Tinted(byte[] mask, int width, int height, Color color)
    {
        // Each alpha once: blue, green, red, alpha, multiplied
        var pixels = new uint[256];
        for (var i = 0; i < 256; i++)
        {
            var alpha = i * color.A / 255.0;
            uint Channel(byte value) => (uint)Math.Round(value * alpha / 255);
            pixels[i] = (uint)Math.Round(alpha) << 24 | Channel(color.R) << 16 | Channel(color.G) << 8 | Channel(color.B);
        }

        var bitmap = new uint[mask.Length];
        for (var i = 0; i < mask.Length; i++)
        {
            bitmap[i] = pixels[mask[i]];
        }

        var image = BitmapSource.Create(width, height, 96, 96, PixelFormats.Pbgra32, null, bitmap, width * 4);
        image.Freeze();
        return image;
    }

    // ---- Images

    private BitmapSource? ImageOf(JsonObject op) => DrawingOp.String(op, "image") is { } id && images.TryGetValue(id, out var image) ? image.Source : null;

    /// <summary>Images, not smoothed when the operation says so.</summary>
    private static void Paint(DrawingContext context, JsonObject op, Action<DrawingContext> paint)
    {
        if (!DrawingOp.Flag(op, "pixelated"))
        {
            paint(context);
            return;
        }

        var group = new DrawingGroup();
        using (var drawing = group.Open())
        {
            paint(drawing);
        }

        RenderOptions.SetBitmapScalingMode(group, BitmapScalingMode.NearestNeighbor);
        group.Freeze();
        context.DrawDrawing(group);
    }

    private void Tiles(DrawingContext context, JsonObject op)
    {
        if (DrawingOp.Box(op, "rect") is not { } box || DrawingOp.Box(op, "tile") is not { } tile || DrawingOp.Numbers(op, "step", 2) is not { } step || DrawingOp.Numbers(op, "count", 2) is not { } count
            || tile[2] <= 0 || tile[3] <= 0 || ImageOf(op) is not { } image)
        {
            return;
        }

        var total = count[0] * count[1];
        if (total > 64 && Math.Abs(step[0] - tile[2]) < 0.01 && Math.Abs(step[1] - tile[3]) < 0.01)
        {
            var brush = new ImageBrush(image) { TileMode = TileMode.Tile, Viewport = RectOf(tile), ViewportUnits = BrushMappingMode.Absolute, Stretch = Stretch.Fill };
            brush.Freeze();
            Paint(context, op, drawing => drawing.DrawRectangle(brush, null, RectOf(box)));
            return;
        }

        if (total > MaxTiles)
        {
            return;
        }

        context.PushClip(new RectangleGeometry(RectOf(box)));
        Paint(context, op, drawing =>
        {
            for (var row = 0; row < count[1]; row++)
            {
                for (var column = 0; column < count[0]; column++)
                {
                    drawing.DrawImage(image, new Rect(tile[0] + column * step[0], tile[1] + row * step[1], tile[2], tile[3]));
                }
            }
        });
        context.Pop();
    }

    // ---- Texts

    /// <summary>The families of this Windows, by any of their names.</summary>
    private static readonly Lazy<HashSet<string>> Installed = new(() =>
    {
        var names = new HashSet<string>(StringComparer.OrdinalIgnoreCase);
        foreach (var family in Fonts.SystemFontFamilies)
        {
            names.Add(family.Source);
            names.UnionWith(family.FamilyNames.Values);
        }

        return names;
    });

    private Font FontOf(JsonObject font)
    {
        var key = font.ToJsonString();
        if (fonts.TryGetValue(key, out var known))
        {
            return known;
        }

        // Installed ones only: WPF would read a name with a path or an address in it from there
        var families = (font["family"] as JsonArray)?.OfType<JsonValue>().Select(f => f.TryGetValue<string>(out var name) ? name : "").Select(name => name.ToLowerInvariant() switch
        {
            "system-ui" or "ui-sans-serif" or "-apple-system" or "blinkmacsystemfont" => SystemFonts.MessageFontFamily.Source,
            "sans-serif" => "Arial",
            "serif" or "ui-serif" => "Times New Roman",
            "monospace" or "ui-monospace" => "Consolas",
            "cursive" => "Comic Sans MS",
            "fantasy" => "Impact",
            "ui-rounded" or "emoji" or "math" or "fangsong" => "",
            _ => name,
        }).Where(name => name.Length > 0 && !name.Contains(',') && Installed.Value.Contains(name)).Distinct(StringComparer.OrdinalIgnoreCase).ToList() ?? new List<string>();
        if (families.Count == 0)
        {
            families.Add("Times New Roman");
        }

        var size = Math.Clamp(DrawingOp.Number(font, "size", 16), 0.1, 2000);
        var weight = FontWeight.FromOpenTypeWeight((int)Math.Round(Math.Clamp(DrawingOp.Number(font, "weight", 400), 1, 999)));
        var typeface = new Typeface(new FontFamily(string.Join(", ", families)), DrawingOp.Flag(font, "italic") ? FontStyles.Italic : FontStyles.Normal, weight, FontStretches.Normal);
        known = new Font(key, typeface, size, DrawingOp.Flag(font, "smallCaps"));
        if (fonts.Count >= 1000)
        {
            fonts.Clear();
        }

        fonts[key] = known;
        return known;
    }

    private FormattedText Format(Font font, string text, bool rtl, Color color)
    {
        if (texts.TryGetValue((font.Key, text, rtl, color), out var known))
        {
            return known;
        }

        // One line, whatever it has
        var line = text.Any(Breaks) ? string.Concat(text.Select(c => Breaks(c) ? ' ' : c)) : text;
        var brush = new SolidColorBrush(color);
        brush.Freeze();
        // Ideal: advances as the font has them, at any scale; 1 pixel a DIP, so that a change of DPI moves nothing
        known = new FormattedText(font.SmallCaps ? line.ToUpperInvariant() : line, CultureInfo.CurrentUICulture, rtl ? FlowDirection.RightToLeft : FlowDirection.LeftToRight, font.Typeface, font.Size, brush, digits, TextFormattingMode.Ideal, 1);
        if (font.SmallCaps)
        {
            for (var i = 0; i < line.Length; i++)
            {
                if (char.ToUpperInvariant(line[i]) != line[i])
                {
                    known.SetFontSize(font.Size * 0.8, i, 1);
                }
            }
        }

        if (texts.Count >= MaxTexts)
        {
            texts.Clear();
        }

        texts[(font.Key, text, rtl, color)] = known;
        return known;
    }

    private static bool Breaks(char c) => char.GetUnicodeCategory(c) is UnicodeCategory.Control or UnicodeCategory.LineSeparator or UnicodeCategory.ParagraphSeparator;

    private double Width(Font font, string text)
    {
        if (text.Length == 0)
        {
            return 0;
        }

        if (!widths.TryGetValue((font.Key, text), out var width))
        {
            if (widths.Count >= 5 * MaxTexts)
            {
                widths.Clear();
            }

            width = Format(font, text, false, Colors.Black).WidthIncludingTrailingWhitespace;
            widths[(font.Key, text)] = width;
        }

        return width;
    }

    private void Text(DrawingContext context, JsonObject op)
    {
        if (DrawingOp.String(op, "text") is not { } text || op["font"] is not JsonObject described || ColorOf(op["color"]) is not { } color)
        {
            return;
        }

        var font = FontOf(described);
        var x = DrawingOp.Number(op, "x", 0);
        var y = DrawingOp.Number(op, "y", 0);
        var letter = DrawingOp.Number(op, "letterSpacing", 0);
        var space = Width(font, " ") + letter + DrawingOp.Number(op, "wordSpacing", 0);
        var rtl = DrawingOp.Flag(op, "rtl");

        // On the baseline; a text from right to left is drawn from its right edge
        void Show(string part, double at, double width)
        {
            var formatted = Format(font, part, rtl, color);
            context.DrawText(formatted, new Point(rtl ? at + width : at, y - formatted.Baseline));
        }

        // Each word where the widths of those before put it, as they were measured; from the right, the first word is last
        var words = text.Split(' ');
        foreach (var word in rtl ? words.Reverse() : words)
        {
            if (word.Length > 0)
            {
                var width = Width(font, word);
                if (letter == 0)
                {
                    Show(word, x, width);
                    x += width;
                }
                else
                {
                    // Spaced letters are drawn one by one, each where the text before it ends: kerning stays
                    var length = word.EnumerateRunes().Count();
                    var at = 0;
                    var elements = StringInfo.GetTextElementEnumerator(word);
                    while (elements.MoveNext())
                    {
                        var element = elements.GetTextElement();
                        var own = Width(font, element);
                        var end = Width(font, word[..(elements.ElementIndex + element.Length)]);
                        Show(element, rtl ? x + width - end + letter * (length - at - 1) : x + end - own + letter * at, own);
                        at += element.EnumerateRunes().Count();
                    }

                    x += width + letter * length;
                }
            }

            x += space;
        }
    }
}
