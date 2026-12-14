using System.Text.Json;
using System.Text.Json.Nodes;

namespace GuiHost.Core;

/// <summary>
/// Reads the drawing operations of a surface ($defs.drawing in contract/protocol.json). What does not follow the
/// contract reads as null: it is not drawn.
/// </summary>
public static class DrawingOp
{
    /// <summary>An array of <paramref name="count"/> finite numbers (any even count from 4 with -1, for points).</summary>
    public static double[]? Numbers(JsonObject op, string name, int count)
    {
        if (op[name] is not JsonArray array || (count >= 0 ? array.Count != count : array.Count < 4 || array.Count % 2 != 0))
        {
            return null;
        }

        var numbers = new double[array.Count];
        for (var i = 0; i < numbers.Length; i++)
        {
            if (Number(array[i]) is not { } number)
            {
                return null;
            }

            numbers[i] = number;
        }

        return numbers;
    }

    /// <summary>A box, [x, y, width, height], its size never negative.</summary>
    public static double[]? Box(JsonObject op, string name)
    {
        if (Numbers(op, name, 4) is not { } box)
        {
            return null;
        }

        box[2] = Math.Max(0, box[2]);
        box[3] = Math.Max(0, box[3]);
        return box;
    }

    public static double Number(JsonObject op, string name, double fallback) => Number(op[name]) ?? fallback;

    public static bool Flag(JsonObject op, string name) => op[name] is JsonValue v && v.TryGetValue<bool>(out var b) && b;

    public static string? String(JsonObject op, string name) => op[name] is JsonValue v && v.TryGetValue<string>(out var s) ? s : null;

    /// <summary>Alpha, red, green and blue, from 0 to 255, of an rgba: [red, green, blue, alpha from 0 to 1].</summary>
    public static (byte A, byte R, byte G, byte B)? Color(JsonNode? node)
    {
        if (node is not JsonArray { Count: 4 } c || Number(c[0]) is not { } r || Number(c[1]) is not { } g || Number(c[2]) is not { } b || Number(c[3]) is not { } a)
        {
            return null;
        }

        static byte Byte(double value) => (byte)Math.Round(Math.Clamp(value, 0, 255));
        return (Byte(a * 255), Byte(r), Byte(g), Byte(b));
    }

    /// <summary>The box of the caret, where an input method composes; null when none is drawn.</summary>
    public static double[]? Caret(JsonArray? ops) =>
        ops?.OfType<JsonObject>().Where(op => Flag(op, "caret")).Select(op => Box(op, "rect")).FirstOrDefault(box => box is not null);

    /// <summary>The texts drawn, for tests and assistive technologies.</summary>
    public static string Text(JsonArray? ops) =>
        string.Join(" ", ops?.OfType<JsonObject>().Where(op => String(op, "o") == "text").Select(op => String(op, "text")).Where(text => text is not null) ?? Array.Empty<string>());

    private static double? Number(JsonNode? node) => node is JsonValue v && v.GetValueKind() == JsonValueKind.Number && v.TryGetValue<double>(out var d) && double.IsFinite(d) ? d : null;
}

/// <summary>The alpha of a shadow, a byte a pixel: a box with rounded corners, blurred; or what is around it.</summary>
public static class ShadowMask
{
    private const int Lines = 4;

    /// <summary>The most pixels of a mask: one past it, scaled down by the caller, is as good, being blurred.</summary>
    public const double MaxPixels = 16e6;

    /// <summary>
    /// Lengths in pixels, the box from the corner of the mask; <paramref name="radii"/>: the horizontal and the vertical
    /// radius of the top left, top right, bottom right and bottom left corners. Null when it has no pixel, or too many.
    /// </summary>
    /// <param name="sigma">the standard deviation of the blur</param>
    /// <param name="around">what is around the box instead of it</param>
    public static byte[]? Create(int width, int height, double[] box, double[]? radii, double sigma, bool around)
    {
        // Three box blurs are a Gaussian one to the eye
        var radius = (int)Math.Round((Math.Sqrt(4 * Math.Clamp(sigma, 0, 10000) * Math.Clamp(sigma, 0, 10000) + 1) - 1) / 2);
        // What is past the edges of the mask matters to what is inside them
        var margin = 3 * radius;
        var wide = width + 2.0 * margin;
        var high = height + 2.0 * margin;
        if (width < 1 || height < 1 || wide * high > 4 * MaxPixels)
        {
            return null;
        }

        var (w, h) = ((int)wide, (int)high);
        var mask = new byte[w * h];
        var line = new double[w + 1];
        for (var y = 0; y < h; y++)
        {
            Array.Clear(line);
            for (var i = 0; i < Lines; i++)
            {
                if (Span(box, radii, y - margin + (i + 0.5) / Lines) is var (left, right))
                {
                    Cover(line, w, left + margin, right + margin);
                }
            }

            for (var x = 0; x < w; x++)
            {
                var covered = Math.Min(1, line[x] / Lines);
                mask[y * w + x] = (byte)Math.Round(255 * (around ? 1 - covered : covered));
            }
        }

        if (radius > 0)
        {
            var other = new byte[mask.Length];
            for (var pass = 0; pass < 3; pass++)
            {
                for (var y = 0; y < h; y++)
                {
                    BlurRow(mask.AsSpan(y * w, w), other.AsSpan(y * w, w), radius);
                }

                BlurColumns(other, mask, w, h, radius);
            }
        }

        if (margin == 0)
        {
            return mask;
        }

        var cut = new byte[width * height];
        for (var y = 0; y < height; y++)
        {
            Array.Copy(mask, (y + margin) * w + margin, cut, y * width, width);
        }

        return cut;
    }

    /// <summary>From where to where the box is, on a horizontal line.</summary>
    private static (double Left, double Right)? Span(double[] box, double[]? radii, double y)
    {
        var fromTop = y - box[1];
        var fromBottom = box[1] + box[3] - y;
        if (fromTop <= 0 || fromBottom <= 0)
        {
            return null;
        }

        double Inset(int corner, double edge)
        {
            if (radii is null || radii[2 * corner + 1] <= edge)
            {
                return 0;
            }

            var up = 1 - edge / radii[2 * corner + 1];
            return radii[2 * corner] * (1 - Math.Sqrt(1 - up * up));
        }

        var left = box[0] + Math.Max(Inset(0, fromTop), Inset(3, fromBottom));
        var right = box[0] + box[2] - Math.Max(Inset(1, fromTop), Inset(2, fromBottom));
        return right > left ? (left, right) : null;
    }

    private static void Cover(double[] line, int width, double left, double right)
    {
        left = Math.Max(0, left);
        right = Math.Min(width, right);
        if (right <= left)
        {
            return;
        }

        var (first, last) = ((int)left, (int)right);
        if (first == last)
        {
            line[first] += right - left;
            return;
        }

        line[first] += first + 1 - left;
        for (var x = first + 1; x < last; x++)
        {
            line[x]++;
        }

        line[last] += right - last;
    }

    private static void BlurRow(ReadOnlySpan<byte> from, Span<byte> to, int radius)
    {
        var size = 2 * radius + 1;
        var last = from.Length - 1;
        long sum = 0;
        for (var i = -radius; i <= radius; i++)
        {
            sum += from[Math.Clamp(i, 0, last)];
        }

        for (var i = 0; i <= last; i++)
        {
            to[i] = (byte)((sum + radius) / size);
            sum += from[Math.Min(i + radius + 1, last)] - from[Math.Max(i - radius, 0)];
        }
    }

    /// <summary>All the columns at once, row by row: much faster than one after the other, each across the memory.</summary>
    private static void BlurColumns(byte[] from, byte[] to, int width, int height, int radius)
    {
        var size = 2 * radius + 1;
        var sums = new long[width];
        for (var i = -radius; i <= radius; i++)
        {
            var row = Math.Clamp(i, 0, height - 1) * width;
            for (var x = 0; x < width; x++)
            {
                sums[x] += from[row + x];
            }
        }

        for (var y = 0; y < height; y++)
        {
            var row = y * width;
            var next = Math.Min(y + radius + 1, height - 1) * width;
            var gone = Math.Max(y - radius, 0) * width;
            for (var x = 0; x < width; x++)
            {
                to[row + x] = (byte)((sums[x] + radius) / size);
                sums[x] += from[next + x] - from[gone + x];
            }
        }
    }
}
