using System.Text.Json.Nodes;
using Xunit;

namespace GuiHost.Core.Tests;

public class SurfaceTests
{
    private static readonly string[] None = Array.Empty<string>();

    private static NodeTree Surface(string ops)
    {
        var tree = new NodeTree();
        tree.Apply(new PatchOp[] { new CreateOp(22, "surface", null, 0, new JsonObject { ["ops"] = JsonNode.Parse(ops) }) });
        return tree;
    }

    private static string Letters(NodeTree tree) => DrawingOp.Text(tree.Find(22)!.Prop("ops") as JsonArray);

    [Theory]
    [InlineData(1, 1, "a X Y c")]
    [InlineData(0, 3, "X Y")]
    [InlineData(3, 0, "a b c X Y")]
    public void ASpliceChangesAPartOfTheOps(int from, int remove, string expected)
    {
        var tree = Surface("""[{"o":"text","text":"a"},{"o":"text","text":"b"},{"o":"text","text":"c"}]""");
        var result = tree.Apply(new[] { new SpliceOp(22, from, remove, (JsonArray)JsonNode.Parse("""[{"o":"text","text":"X"},{"o":"text","text":"Y"}]""")!) });
        Assert.Empty(result.Warnings);
        Assert.Equal(new[] { 22 }, result.Updated);
        Assert.Equal(expected, Letters(tree));
    }

    [Theory]
    [InlineData(22, -1, 0)]
    [InlineData(22, 2, 0)]
    [InlineData(22, 1, int.MaxValue)]
    [InlineData(22, 0, 2)]
    [InlineData(23, 0, 0)]
    public void ASplicePastTheOpsIsIgnored(int node, int from, int remove)
    {
        var tree = Surface("""[{"o":"text","text":"a"}]""");
        var result = tree.Apply(new[] { new SpliceOp(node, from, remove, new JsonArray()) });
        Assert.Single(result.Warnings);
        Assert.Empty(result.Updated);
        Assert.Equal("a", Letters(tree));
    }

    [Fact]
    public void WhatDoesNotFollowTheContractReadsAsNothing()
    {
        var op = (JsonObject)JsonNode.Parse("""{"rect":[1,2,-3,4],"points":[1,2,3],"short":[1,2],"text":[1,"2",3,4],"color":[300,-5,10,0.5],"caret":1}""")!;
        Assert.Equal(new double[] { 1, 2, 0, 4 }, DrawingOp.Box(op, "rect"));
        Assert.Null(DrawingOp.Numbers(op, "points", -1));
        Assert.Null(DrawingOp.Box(op, "short"));
        Assert.Null(DrawingOp.Box(op, "text"));
        Assert.Null(DrawingOp.Box(op, "none"));
        Assert.Equal(((byte)128, (byte)255, (byte)0, (byte)10), DrawingOp.Color(op["color"]));
        Assert.Null(DrawingOp.Color(op["rect"]!.DeepClone() is JsonArray a && a.Remove(a[0]) ? a : null));
        Assert.False(DrawingOp.Flag(op, "caret"));
        Assert.Null(DrawingOp.Caret(null));
        Assert.Equal("", DrawingOp.Text(null));
        Assert.Equal(new double[] { 5, 6, 1, 16 }, DrawingOp.Caret((JsonArray)JsonNode.Parse("""[3,{"o":"fill","rect":[0,0,1,1]},{"o":"fill","rect":[5,6,1,16],"caret":true}]""")!));
    }

    [Fact]
    public void ThePointIsSentWithTheCellAndAMoveWhenItChanges()
    {
        var pointer = new PointerTracker();
        var press = pointer.Press("left", (0, 1), None, (10.5, 3));
        Assert.Equal((10.5, 3.0), (press.X.Value, press.Y.Value));
        Assert.Null(pointer.Move((0, 1), None, (10.5, 3)));
        var move = pointer.Move((0, 1), None, (11, 3))!;
        Assert.Equal((0, 1, 11.0, "left"), (move.Row, move.Column, move.X.Value, move.Button));
        pointer.Release("left", (0, 1), None, (11, 3));
        var leave = pointer.Leave(None)!;
        Assert.Equal((11.0, 3.0), (leave.X.Value, leave.Y.Value));
        // Away from a surface, no point
        Assert.False(new PointerTracker().Move((1, 2), None)!.X.IsSet);
    }

    [Fact]
    public void AWheelOverASurfaceIsInPixels()
    {
        var notch = PointerTracker.SurfaceNotch(3, 600);
        Assert.Equal(100, notch, 6);
        Assert.Equal(600, PointerTracker.SurfaceNotch(-1, 600));
        Assert.Equal(
            "{\"type\":\"pointer\",\"node\":0,\"action\":\"wheel\",\"row\":1,\"column\":2,\"button\":null,\"modifiers\":[],\"rows\":0,\"columns\":0,\"x\":20.5,\"y\":30,\"dx\":0,\"dy\":25}",
            MessageCodec.Serialize(PointerTracker.Scroll((1, 2), (20.5, 30), -30, 0, 100, None)!));
        var right = PointerTracker.Scroll((1, 2), (20.5, 30), 0, 120, 100, None)!;
        Assert.Equal((100.0, 0.0), (right.Dx.Value, right.Dy.Value));
        Assert.Null(PointerTracker.Scroll((1, 2), (20.5, 30), 0, 0, 100, None));
    }

    [Fact]
    public void AShadowIsItsBoxBlurred()
    {
        var sharp = ShadowMask.Create(20, 20, new double[] { 5, 5, 10, 10.5 }, null, 0, false)!;
        Assert.Equal((255, 0, 255), (sharp[5 * 20 + 5], sharp[5 * 20 + 4], sharp[14 * 20 + 14]));
        // Half covered
        Assert.InRange(sharp[15 * 20 + 10], 126, 129);

        var blurred = ShadowMask.Create(60, 60, new double[] { 20, 20, 20, 20 }, null, 4, false)!;
        int At(int x, int y) => blurred[y * 60 + x];
        Assert.InRange(At(30, 30), 240, 255);
        // A Gaussian is at half on the edge
        Assert.InRange((At(19, 30) + At(20, 30)) / 2, 118, 137);
        Assert.Equal(At(10, 30), At(49, 30));
        Assert.Equal(At(30, 10), At(10, 30));
        Assert.InRange(At(14, 30), At(13, 30) + 1, At(16, 30) - 1);
        Assert.Equal(0, At(0, 0));
    }

    [Fact]
    public void TheCornersOfAShadowAreRound()
    {
        var radii = new double[] { 10, 10, 0, 0, 10, 5, 0, 0 };
        var mask = ShadowMask.Create(40, 40, new double[] { 0, 0, 40, 40 }, radii, 0, false)!;
        Assert.Equal((0, 255, 0, 255), (mask[0], mask[39], mask[39 * 40 + 39], mask[39 * 40]));
        // The circle of the top left corner: at (2, 4), out of it; at (4, 4), in it
        Assert.Equal((0, 255), (mask[1 * 40 + 1], mask[4 * 40 + 4]));
    }

    [Fact]
    public void AnInsetShadowIsWhatIsAroundTheBox()
    {
        var mask = ShadowMask.Create(40, 40, new double[] { 0, 0, 40, 40 }, null, 4, true)!;
        // Blurred from past the edges: half there, none in the middle
        Assert.InRange((mask[20 * 40] + 127) / 2, 105, 128);
        Assert.Equal(0, mask[20 * 40 + 20]);
        Assert.True(mask[0] > mask[20 * 40]);
    }

    [Fact]
    public void AShadowOfTooManyPixelsIsNotMade()
    {
        Assert.Null(ShadowMask.Create(100000, 100000, new double[] { 0, 0, 1, 1 }, null, 1, false));
        Assert.Null(ShadowMask.Create(1, 1, new double[] { 0, 0, 1, 1 }, null, 1e300, false));
        Assert.Null(ShadowMask.Create(0, 5, new double[] { 0, 0, 1, 1 }, null, 1, false));
        Assert.Equal(new byte[] { 0, 0 }, ShadowMask.Create(2, 1, new double[] { -1e300, 5, 1e301, 1 }, new double[] { 1, 1, 1, 1, 1, 1, 1, 1 }, 0, false));
    }
}
