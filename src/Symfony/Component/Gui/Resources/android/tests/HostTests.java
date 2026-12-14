package org.symfony.gui;

import android.content.res.AssetManager;
import java.io.*;
import java.nio.charset.StandardCharsets;
import java.util.*;
import org.json.*;

final class HostTests {
  static String text(AssetManager assets, String path) throws Exception {
    try (InputStream input = assets.open(path);
        ByteArrayOutputStream output = new ByteArrayOutputStream()) {
      byte[] bytes = new byte[8192];
      for (int n; (n = input.read(bytes)) != -1; ) output.write(bytes, 0, n);
      return new String(output.toByteArray(), StandardCharsets.UTF_8);
    }
  }

  static void check(boolean value, String message) {
    if (!value) throw new AssertionError(message);
  }

  static void equal(Object a, Object b) throws Exception {
    if (a instanceof JSONObject && b instanceof JSONObject) {
      JSONObject x = (JSONObject) a, y = (JSONObject) b;
      check(x.length() == y.length(), "Object size mismatch: " + x + " / " + y);
      Iterator<String> keys = x.keys();
      while (keys.hasNext()) {
        String key = keys.next();
        check(y.has(key), "Missing " + key);
        equal(x.get(key), y.get(key));
      }
    } else if (a instanceof JSONArray && b instanceof JSONArray) {
      JSONArray x = (JSONArray) a, y = (JSONArray) b;
      check(x.length() == y.length(), "Array size mismatch");
      for (int i = 0; i < x.length(); ++i) equal(x.get(i), y.get(i));
    } else if (a instanceof Number && b instanceof Number) {
      check(((Number) a).doubleValue() == ((Number) b).doubleValue(), "Number mismatch");
    } else check(Objects.equals(a, b), "Value mismatch: " + a + " / " + b);
  }

  static void run(AssetManager assets) throws Exception {
    JSONArray frames = new JSONObject(text(assets, "fixtures/frames.json")).getJSONArray("frames");
    for (int i = 0; i < frames.length(); ++i) {
      JSONObject fixture = frames.getJSONObject(i);
      String hex = fixture.getString("hex");
      byte[] bytes = new byte[hex.length() / 2];
      for (int j = 0; j < bytes.length; ++j)
        bytes[j] = (byte) Integer.parseInt(hex.substring(j * 2, j * 2 + 2), 16);
      ByteArrayOutputStream encoded = new ByteArrayOutputStream();
      Frames.write(encoded, new JSONObject(fixture.getString("json")));
      check(Arrays.equals(bytes, encoded.toByteArray()), "Frame encoding differs from fixture");
      equal(
          new JSONObject(fixture.getString("json")),
          Frames.read(
              new FilterInputStream(new ByteArrayInputStream(bytes)) {
                @Override
                public int read(byte[] buffer, int start, int count) throws IOException {
                  return super.read(buffer, start, Math.min(1, count));
                }
              }));
    }
    HostSession.parseManifest(text(assets, "fixtures/manifest.json"));
    try {
      HostSession.parseManifest(
          "{manifest:2,launch:{mode:'embedded'},app:{name:'Test',id:'com.acme.test'}}");
      throw new AssertionError("Unknown manifest accepted");
    } catch (JSONException expected) {
    }
    JSONArray messages = new JSONArray(text(assets, "fixtures/messages.json"));
    Map<String, JSONObject> patches = new HashMap<>();
    for (int i = 0; i < messages.length(); ++i) {
      JSONObject item = messages.getJSONObject(i);
      patches.put(item.getString("name"), item.getJSONObject("message"));
    }
    check(HostActivity.limit("😀", "😀é日", 2).equals("😀é"), "Emoji limit failed");
    check(HostActivity.limit("abc", "ab日c", 3).equals("abc"), "Replacement limit failed");
    check(HostActivity.limit("abcd", "abcde", 2).equals("abcd"), "Overlong value grew");
    NodeTree tree = new NodeTree();
    JSONArray steps = new JSONObject(text(assets, "fixtures/session.json")).getJSONArray("steps");
    for (int i = 0; i < steps.length(); ++i) {
      JSONObject step = steps.getJSONObject(i);
      tree.apply(patches.get(step.getString("patch")).getJSONArray("ops"));
      equal(step.get("tree"), tree.snapshot());
    }
    NodeTree empty = new NodeTree();
    empty.apply(new JSONArray("[{op:'create',id:1,kind:'label',parent:null,index:0,props:[]}]"));
    check(empty.nodes.get(1).props.length() == 0, "Empty-array props were rejected");
    NodeTree cycle = new NodeTree();
    cycle.apply(
        new JSONArray(
            "[{op:'create',id:1,kind:'stack',parent:null,index:0,props:{}},{op:'create',id:2,kind:'stack',parent:1,index:0,props:{}},{op:'move',id:1,parent:2,index:0}]"));
    check(cycle.root == 1 && cycle.nodes.get(2).parent == 1, "Cycle was accepted");
    cycle.apply(
        new JSONArray(
            "[{op:'update',id:2,props:{text:'x'}},{op:'update',id:2,props:{text:null}}]"));
    check(!cycle.nodes.get(2).props.has("text"), "Null property retained");
    for (int i = 0; i < messages.length(); ++i) {
      JSONObject message = messages.getJSONObject(i).getJSONObject("message");
      ByteArrayOutputStream output = new ByteArrayOutputStream();
      Frames.write(output, message);
      equal(message, Frames.read(new ByteArrayInputStream(output.toByteArray())));
    }
    try {
      Frames.read(new ByteArrayInputStream(new byte[] {1, 0, 0, 1}));
      throw new AssertionError("Oversized frame accepted");
    } catch (IOException expected) {
    }
    try {
      Frames.read(new ByteArrayInputStream(new byte[] {0, 0, 0, 4, '{'}));
      throw new AssertionError("Truncated frame accepted");
    } catch (IOException expected) {
    }
    check(
        Frames.matches("abc", "abc")
            && !Frames.matches("abc", "ab")
            && !Frames.matches("abc", "abd"),
        "Token comparison failed");
    authentication();
  }

  static void authentication() throws Exception {
    String token = "0123456789abcdef0123456789abcdef";
    JSONObject auth =
        new JSONObject().put("type", "auth").put("protocol", 1).put("token", token);
    android.os.StrictMode.ThreadPolicy policy = android.os.StrictMode.getThreadPolicy();
    android.os.StrictMode.setThreadPolicy(
        new android.os.StrictMode.ThreadPolicy.Builder(policy).permitNetwork().build());
    try (java.net.ServerSocket listener = new java.net.ServerSocket(0)) {
      for (int attempt = 0; attempt < 4; ++attempt)
        try (java.net.Socket client = new java.net.Socket("127.0.0.1", listener.getLocalPort());
            java.net.Socket candidate = listener.accept()) {
          boolean accepted = false;
          long start = System.nanoTime();
          Thread slow = null;
          if (attempt == 0) Frames.write(client.getOutputStream(), auth);
          else if (attempt == 1)
            Frames.write(
                client.getOutputStream(), new JSONObject(auth.toString()).put("token", "no"));
          else if (attempt == 2)
            // The length of a frame larger than what authenticates
            client.getOutputStream().write(new byte[] {0, 0, 32, 0});
          else {
            // A byte at a time, each in the time of a read
            client.getOutputStream().write(new byte[] {0, 0, 1, 0});
            slow =
                new Thread(
                    () -> {
                      try {
                        for (int i = 0; i < 200; ++i) {
                          client.getOutputStream().write(' ');
                          Thread.sleep(50);
                        }
                      } catch (Exception closed) {
                      }
                    });
            slow.start();
          }
          try {
            accepted = HostSession.authenticates(candidate, token);
          } catch (IOException refused) {
          }
          double seconds = (System.nanoTime() - start) / 1e9;
          check(accepted == (attempt == 0), "Authentication " + attempt + ": " + accepted);
          check(seconds < 4, "Authentication " + attempt + " took " + seconds + " s");
        }
    }
    android.os.StrictMode.setThreadPolicy(policy);
  }

  static void runControls(HostActivity activity) throws Exception {
    HostSession session = new HostSession();
    activity.session = session;
    session.tree.apply(
        new JSONArray(
            "[{op:'create',id:1,kind:'stack',parent:null,index:0,props:{}},{op:'create',id:2,kind:'textfield',parent:1,index:0,props:{value:'',maxLength:1}},{op:'create',id:3,kind:'password',parent:1,index:1,props:{value:''}},{op:'create',id:4,kind:'number',parent:1,index:2,props:{value:'1',min:0,max:10,step:0.5}},{op:'create',id:5,kind:'checkbox',parent:1,index:3,props:{text:'Disabled',disabled:true,checked:true}}]"));
    activity.render(null);
    HostActivity.Input field = (HostActivity.Input) activity.views.get(2);
    HostActivity.Input password = (HostActivity.Input) activity.views.get(3);
    check(
        password.getTransformationMethod()
            instanceof android.text.method.PasswordTransformationMethod,
        "Password is not secure");
    check(
        (password.getInputType() & android.text.InputType.TYPE_TEXT_VARIATION_PASSWORD) != 0,
        "Password IME mode is not secure");
    check(!activity.views.get(5).isEnabled(), "Disabled checkbox is interactive");
    HostActivity.NumberField number = (HostActivity.NumberField) activity.views.get(4);
    check(
        !(number.input.getKeyListener() instanceof android.text.method.DigitsKeyListener),
        "Number field discards composed text");
    number.getChildAt(2).performClick();
    check(
        session.tree.nodes.get(4).props.getString("value").equals("1.5"),
        "Number step did not reach model");
    check(Stepping.step("1", 1, 0.0, 1.1, 0.7).equals("1"), "Number step moved backwards");
    check(Stepping.snap(1.1, 0, 1.1, 0.7) == 0.7, "Slider is off its steps");
    session.tree.apply(
        new JSONArray(
            "[{op:'create',id:3,kind:'label',parent:1,index:1,props:{text:'Replacement'}}]"));
    activity.render(null);
    check(
        !(activity.views.get(3) instanceof HostActivity.Input),
        "Recreated node retained its old native control");
    session.tree.apply(
        new JSONArray(
            "[{op:'create',id:6,kind:'listbox',parent:1,index:4,props:{choices:['A','B'],selected:[0]}}]"));
    activity.render(null);
    android.widget.LinearLayout choices = (android.widget.LinearLayout) activity.views.get(6);
    choices.getChildAt(1).performClick();
    check(
        !((android.widget.CompoundButton) choices.getChildAt(0)).isChecked(),
        "Single selection retained previous checkmark");
    choices.getChildAt(1).performClick();
    check(
        ((android.widget.CompoundButton) choices.getChildAt(1)).isChecked(),
        "Single selection was unchecked");
    HostActivity.Surface surface = activity.new Surface(99);
    surface.setFocusable(false);
    activity.root.addView(surface);
    android.os.StrictMode.ThreadPolicy policy = android.os.StrictMode.getThreadPolicy();
    android.os.StrictMode.setThreadPolicy(
        new android.os.StrictMode.ThreadPolicy.Builder(policy).permitNetwork().build());
    try (java.net.ServerSocket listener = new java.net.ServerSocket(0);
        java.net.Socket sender = new java.net.Socket("127.0.0.1", listener.getLocalPort());
        java.net.Socket receiver = listener.accept()) {
      receiver.setSoTimeout(1000);
      session.peer = sender;
      for (int action :
          new int[] {android.view.MotionEvent.ACTION_DOWN, android.view.MotionEvent.ACTION_UP}) {
        android.view.MotionEvent motion = android.view.MotionEvent.obtain(0, 1, action, 1, 1, 0);
        surface.onTouchEvent(motion);
        motion.recycle();
      }
      for (String action : new String[] {"press", "release", "leave"}) {
        check(
            Frames.read(receiver.getInputStream()).getString("action").equals(action),
            "Touch sequence differs");
      }
      // Alt and C make a character on the virtual keyboard: text. Alt and B make none: a shortcut
      for (int code : new int[] {android.view.KeyEvent.KEYCODE_C, android.view.KeyEvent.KEYCODE_B})
        surface.onKeyDown(
            code,
            new android.view.KeyEvent(
                0,
                0,
                android.view.KeyEvent.ACTION_DOWN,
                code,
                0,
                android.view.KeyEvent.META_ALT_ON | android.view.KeyEvent.META_ALT_LEFT_ON,
                android.view.KeyCharacterMap.VIRTUAL_KEYBOARD,
                0));
      JSONObject typed = Frames.read(receiver.getInputStream());
      check(typed.optString("text").equals("ç"), "Alt and C sent " + typed);
      JSONObject shortcut = Frames.read(receiver.getInputStream());
      check(shortcut.getString("key").equals("alt+b"), "Alt and B sent " + shortcut);

      session.tree.apply(
          new JSONArray(
              "[{op:'create',id:7,kind:'list',parent:1,index:5,props:{items:[{label:'A'},{label:'B'}],multiple:true,checked:[0]}}]"));
      activity.render(null);
      android.widget.LinearLayout list = (android.widget.LinearLayout) activity.views.get(7);
      check(list.getChildCount() == 3, "A list has no button to confirm");
      list.getChildAt(1).performClick();
      list.getChildAt(2).performClick();
      JSONObject checked = Frames.read(receiver.getInputStream());
      check(
          checked.getString("name").equals("select")
              && checked.getJSONArray("value").toString().equals("[0,1]"),
          "Checking a row sent " + checked);
      JSONObject confirmed = Frames.read(receiver.getInputStream());
      check(
          confirmed.getInt("node") == 7 && confirmed.getString("name").equals("submit"),
          "Confirming a list sent " + confirmed);
      session.peer = null;
    }
    android.os.StrictMode.setThreadPolicy(policy);
    activity.root.removeView(surface);
    runSurface(activity, session);
    field.requestFocus();
    if (activity.getIntent().getBooleanExtra("drop-commits", false)) field.programmatic = true;
    android.view.inputmethod.InputConnection input =
        field.onCreateInputConnection(new android.view.inputmethod.EditorInfo());
    check(input != null, "No input connection");
    input.setComposingText("日本", 1);
    activity.root.post(
        () -> {
          try {
            check(field.getText().toString().equals("日本"), "Preedit was cut before commit");
            check(
                session.tree.nodes.get(2).props.optString("value").isEmpty(),
                "Preedit reached model");
            input.finishComposingText();
            activity.root.post(
                () -> {
                  try {
                    check(
                        session.tree.nodes.get(2).props.getString("value").equals("日"),
                        "Composition commit did not reach model once, within maxLength");
                    // A patch of something else, and the focus going, while it composes
                    field.max = -1;
                    session.tree.apply(
                        new JSONArray("[{op:'update',id:2,props:{maxLength:null,prompt:'x'}}]"));
                    input.setComposingText("本", 1);
                    activity.render(Collections.singleton(2));
                    check(
                        field.getText().toString().equals("日本"), "A patch undid what is composed");
                    field.clearFocus();
                    if (field.isFocused()) activity.views.get(4).requestFocus();
                    check(
                        session.tree.nodes.get(2).props.getString("value").equals("日本"),
                        "What was composed is lost with the focus");
                    activity.receipt("controls-tests.txt", "CONTROLS_TESTS=0\n");
                  } catch (Throwable failure) {
                    activity.receipt("controls-tests.txt", failure.toString());
                  }
                });
          } catch (Throwable failure) {
            activity.receipt("controls-tests.txt", failure.toString());
          }
        });
  }

  static JSONObject message(HostActivity activity, String name) throws Exception {
    JSONArray messages = new JSONArray(text(activity.getAssets(), "fixtures/messages.json"));
    for (int i = 0; i < messages.length(); ++i)
      if (messages.getJSONObject(i).getString("name").equals(name))
        return messages.getJSONObject(i).getJSONObject("message");
    throw new AssertionError("Missing fixture " + name);
  }

  static void near(double value, double expected, double by, String what) {
    check(Math.abs(value - expected) <= by, what + ": " + value + ", not " + expected);
  }

  /** The document of the fixtures: its controls, where they are, its size and what a finger does. */
  static void runSurface(HostActivity activity, HostSession session) throws Exception {
    JSONObject resource = message(activity, "resource");
    session.images.put(resource.getString("id"), SurfacePainter.Images.decode(resource));
    check(session.images.get("a1b2") != null, "The image of the fixtures was not read");
    session.tree.apply(message(activity, "patch-surface").getJSONArray("ops"));
    activity.render(null);
    HostActivity.Document document = (HostActivity.Document) activity.views.get(22);
    float density = activity.density;
    int width = Math.round(400 * density), height = Math.round(500 * density);
    document.measure(
        android.view.View.MeasureSpec.makeMeasureSpec(
            width, android.view.View.MeasureSpec.EXACTLY),
        android.view.View.MeasureSpec.makeMeasureSpec(
            height, android.view.View.MeasureSpec.EXACTLY));
    document.layout(0, 0, width, height);
    for (int id : new int[] {30, 31, 32, 33, 34, 35}) {
      android.view.View control = activity.views.get(id);
      android.graphics.RectF frame =
          SurfacePainter.box(session.tree.nodes.get(id).props, "frame");
      check(control.getParent() == document, "Control " + id + " is not in the document");
      near(control.getLeft(), frame.left * density, 0.51, "Left of " + id);
      near(control.getTop(), frame.top * density, 0.51, "Top of " + id);
      near(control.getWidth(), frame.width() * density, 1, "Width of " + id);
      near(control.getHeight(), frame.height() * density, 1, "Height of " + id);
    }
    HostActivity.Input name = (HostActivity.Input) activity.views.get(30);
    near(name.getTextSize(), 16 * density, 0.01, "Size of the text of a field");
    check(
        name.getLineHeight() + name.getPaddingTop() + name.getPaddingBottom()
            <= name.getHeight() + 1,
        "The text of a field is cut: " + name.getLineHeight() + " in " + name.getHeight());
    android.graphics.Bitmap drawn =
        android.graphics.Bitmap.createBitmap(
            width, height, android.graphics.Bitmap.Config.ARGB_8888);
    document.draw(new android.graphics.Canvas(drawn));
    session.tree.apply(message(activity, "patch-splice").getJSONArray("ops"));
    activity.render(Collections.singleton(22));
    check(document.ops().length() == 2, "Splice left " + document.ops().length() + " operations");

    android.os.StrictMode.ThreadPolicy policy = android.os.StrictMode.getThreadPolicy();
    android.os.StrictMode.setThreadPolicy(
        new android.os.StrictMode.ThreadPolicy.Builder(policy).permitNetwork().build());
    try (java.net.ServerSocket listener = new java.net.ServerSocket(0);
        java.net.Socket sender = new java.net.Socket("127.0.0.1", listener.getLocalPort());
        java.net.Socket receiver = listener.accept()) {
      receiver.setSoTimeout(2000);
      session.peer = sender;
      document.layout(0, 0, width, height + 1);
      JSONObject size = Frames.read(receiver.getInputStream());
      check(size.getString("type").equals("surface"), "The size of a document: " + size);
      near(size.getDouble("width"), width / density, 0.01, "Its width");
      near(size.getDouble("height"), (height + 1) / density, 0.01, "Its height");

      // A tap, on the document itself
      touch(document, density, new float[][] {{300, 30}, {300, 30}});
      JSONObject press = Frames.read(receiver.getInputStream());
      if (press.getString("type").equals("event")) press = Frames.read(receiver.getInputStream());
      check(press.getString("action").equals("press"), "A tap begins with " + press);
      near(press.getDouble("x"), 300, 0.01, "x of a tap");
      near(press.getDouble("y"), 30, 0.01, "y of a tap");
      for (String action : new String[] {"release", "leave"})
        check(
            Frames.read(receiver.getInputStream()).getString("action").equals(action),
            "A tap has no " + action);

      // Up by 100, from a field: the document scrolls, and the field is not pressed
      touch(document, density, new float[][] {{100, 130}, {100, 100}, {100, 60}, {100, 30}});
      double scrolled = 0;
      for (boolean left = false; !left; ) {
        JSONObject moved = Frames.read(receiver.getInputStream());
        left = moved.getString("action").equals("leave");
        if (left) break;
        check(moved.getString("action").equals("wheel"), "A scroll sent " + moved);
        check(moved.getInt("rows") == 0 && moved.getDouble("dx") == 0, "It scrolls by " + moved);
        scrolled += moved.getDouble("dy");
      }
      // Less what it took to know it scrolls: the first move
      near(scrolled, 70, 0.5, "A scroll from a field");

      // Sideways: a drag
      touch(document, density, new float[][] {{300, 30}, {340, 32}, {350, 32}});
      for (String action : new String[] {"press", "move", "move", "release", "leave"}) {
        JSONObject dragged = Frames.read(receiver.getInputStream());
        check(dragged.getString("action").equals(action), "A drag sent " + dragged);
      }

      // Beside a small box, as a finger is
      touch(document, density, new float[][] {{74, 160}, {74, 160}});
      JSONObject toggled = Frames.read(receiver.getInputStream());
      check(
          toggled.optInt("node") == 31 && toggled.optString("name").equals("toggle"),
          "A tap beside a check box sent " + toggled);
      session.peer = null;
    }
    android.os.StrictMode.setThreadPolicy(policy);
    runPainter(session.images);
    session.tree.apply(new JSONArray("[{op:'remove',id:22}]"));
    activity.render(null);
    check(!activity.views.containsKey(30), "A control outlived its document");
    activity.receipt("surface-tests.txt", "SURFACE_TESTS=0\n");
  }

  /** Slow enough not to be a fling. */
  static void touch(android.view.View view, float density, float[][] points) {
    long time = 1000;
    int last = points.length - 1;
    for (int i = 0; i <= points.length; ++i) {
      float[] point = points[Math.min(i, last)];
      int action =
          i == 0
              ? android.view.MotionEvent.ACTION_DOWN
              : i > last
                  ? android.view.MotionEvent.ACTION_UP
                  : android.view.MotionEvent.ACTION_MOVE;
      time += 2000;
      android.view.MotionEvent motion =
          android.view.MotionEvent.obtain(
              1000, time, action, point[0] * density, point[1] * density, 0);
      view.dispatchTouchEvent(motion);
      motion.recycle();
    }
  }

  static int[] draw(SurfacePainter painter, String ops, float scale) throws Exception {
    int side = Math.round(100 * scale);
    android.graphics.Bitmap bitmap =
        android.graphics.Bitmap.createBitmap(side, side, android.graphics.Bitmap.Config.ARGB_8888);
    bitmap.eraseColor(android.graphics.Color.WHITE);
    android.graphics.Canvas canvas = new android.graphics.Canvas(bitmap);
    canvas.scale(scale, scale);
    painter.draw(canvas, new JSONArray(ops), scale);
    check(canvas.getSaveCount() == 1, "Layers are left open");
    int[] pixels = new int[side * side];
    bitmap.getPixels(pixels, 0, side, 0, 0, side, side);
    return pixels;
  }

  static int at(int[] pixels, double x, double y) {
    int side = (int) Math.sqrt(pixels.length);
    return pixels[(int) (y * side / 100) * side + (int) (x * side / 100)];
  }

  static void is(String what, int[] pixels, double x, double y, int expected, int by) {
    int got = at(pixels, x, y);
    for (int shift = 0; shift < 24; shift += 8)
      check(
          Math.abs((got >> shift & 255) - (expected >> shift & 255)) <= by,
          String.format("%s: (%s, %s) is %06x, not %06x", what, x, y, got & 0xffffff, expected));
  }

  /** The box of what is dark, in the units of the operations. */
  static double[] ink(int[] pixels) {
    int side = (int) Math.sqrt(pixels.length);
    double[] box = {side, side, -1, -1};
    for (int i = 0; i < pixels.length; ++i)
      if ((pixels[i] >> 8 & 255) < 128) {
        box[0] = Math.min(box[0], i % side);
        box[1] = Math.min(box[1], i / side);
        box[2] = Math.max(box[2], i % side + 1);
        box[3] = Math.max(box[3], i / side + 1);
      }
    check(box[2] > 0, "A text is not drawn");
    for (int i = 0; i < 4; ++i) box[i] *= 100.0 / side;
    return box;
  }

  static void runPainter(SurfacePainter.Images images) throws Exception {
    SurfaceFonts fonts = new SurfaceFonts();
    SurfacePainter painter = new SurfacePainter(fonts, images);
    android.graphics.Bitmap two =
        android.graphics.Bitmap.createBitmap(
            new int[] {0xffff0000, 0xff0000ff}, 2, 1, android.graphics.Bitmap.Config.ARGB_8888);
    images.put("two", two);
    for (float scale : new float[] {1, 1.5f, 2.75f}) {
      int[] shapes =
          draw(
              painter,
              "[{o:'fill',rect:[10,10,40,40],radii:[20,20,0,0,0,0,0,0],color:[255,0,0,1]},{o:'ring',rect:[60,10,30,30],inner:[65,15,20,20],color:[0,0,255,1]},{o:'poly',points:[10,60,40,60,10,90],color:[0,128,0,1]},{o:'stroke',points:[50,70,90,70],width:10,color:[0,0,0,1],dash:[10,10]}]",
              scale);
      is("A round corner", shapes, 12, 12, 0xffffff, 3);
      is("A sharp corner", shapes, 48, 12, 0xff0000, 3);
      is("A ring", shapes, 62, 25, 0x0000ff, 3);
      is("The hole of a ring", shapes, 75, 25, 0xffffff, 3);
      is("A triangle", shapes, 14, 64, 0x008000, 3);
      is("Out of a triangle", shapes, 36, 86, 0xffffff, 3);
      is("A dash", shapes, 55, 70, 0, 3);
      is("Between dashes", shapes, 65, 70, 0xffffff, 3);
      int[] layers =
          draw(
              painter,
              "[{o:'opacity',opacity:0.5},{o:'fill',rect:[0,0,40,40],color:[255,0,0,1]},{o:'fill',rect:[20,0,40,40],color:[255,0,0,1]},{o:'pop'},{o:'clip',rect:[0,50,20,20]},{o:'fill',rect:[0,50,40,40],color:[0,0,255,1]},{o:'pop'},{o:'transform',matrix:[0,1,-1,0,90,50]},{o:'fill',rect:[0,0,30,10],color:[0,128,0,1]},{o:'pop'},{o:'transform',matrix:[0,0,0,0,0,0]},{o:'fill',rect:[0,0,100,100],color:[0,0,0,1]},{o:'pop'},{o:'pop'}]",
              scale);
      is("A group at half opacity", layers, 10, 20, 0xff8080, 3);
      is("Two boxes of it, one over the other", layers, 30, 20, 0xff8080, 3);
      is("A clip", layers, 10, 60, 0x0000ff, 3);
      is("Out of a clip", layers, 30, 60, 0xffffff, 3);
      is("A turned box", layers, 85, 70, 0x008000, 3);
      is("Out of a turned box", layers, 75, 70, 0xffffff, 3);
      int[] gradients =
          draw(
              painter,
              "[{o:'gradient',rect:[0,0,100,20],line:[20,0,80,0],stops:[[0,[255,0,0,1]],[1,[0,0,255,1]]]},{o:'gradient',rect:[0,30,100,60],ellipse:[50,60,40,20],stops:[[0,[255,0,0,1]],[0.5,[255,0,0,1]],[0.5,[0,0,255,1]],[1,[0,0,255,1]]]}]",
              scale);
      is("A gradient before its line", gradients, 5, 10, 0xff0000, 3);
      is("The middle of a gradient", gradients, 50, 10, 0x800080, 8);
      is("A gradient past its line", gradients, 95, 10, 0x0000ff, 3);
      is("Near the center of an ellipse", gradients, 60, 60, 0xff0000, 3);
      is("An ellipse past its middle", gradients, 50, 75, 0x0000ff, 3);
      is("Past an ellipse", gradients, 2, 32, 0x0000ff, 3);
      int[] shadow =
          draw(
              painter,
              "[{o:'shadow',rect:[30,30,40,40],hole:[30,30,40,20],blur:8,color:[255,0,0,1]}]",
              scale);
      is("The hole of a shadow", shadow, 50, 40, 0xffffff, 3);
      is("A shadow", shadow, 50, 58, 0xff0000, 8);
      is("Past a shadow", shadow, 50, 90, 0xffffff, 3);
      near(at(shadow, 50, 70) >> 8 & 255, 128, 30, "The edge of a shadow");
      // A gaussian of a deviation of 4: 16% are left 4 further
      near(at(shadow, 50, 74) >> 8 & 255, 214, 20, "A shadow, past its edge");
      int[] inset =
          draw(
              painter,
              "[{o:'shadow',rect:[20,20,60,60],hole:[20,20,60,60],blur:8,color:[0,0,255,1],inset:true}]",
              scale);
      is("Out of an inset shadow", inset, 10, 50, 0xffffff, 3);
      is("The middle of an inset shadow", inset, 50, 50, 0xffffff, 3);
      near(at(inset, 21, 50) >> 8 & 255, 145, 30, "The edge of an inset shadow");
      int[] pictures =
          draw(
              painter,
              "[{o:'image',image:'two',rect:[0,0,40,20],pixelated:true},{o:'tiles',image:'two',rect:[0,40,90,20],tile:[-20,40,40,20],step:[50,20],count:[3,1],pixelated:true},{o:'tiles',image:'two',rect:[0,70,100,20],tile:[0,70,20,0.2],step:[20,0.2],count:[5,100],pixelated:true},{o:'image',image:'none',rect:[0,0,100,100]}]",
              scale);
      is("An image, left", pictures, 18, 10, 0xff0000, 3);
      is("An image, right", pictures, 22, 10, 0x0000ff, 3);
      is("A tile cut", pictures, 10, 50, 0x0000ff, 3);
      is("Between tiles", pictures, 25, 50, 0xffffff, 3);
      is("The next tile", pictures, 40, 50, 0xff0000, 3);
      is("Past the box of the tiles", pictures, 95, 50, 0xffffff, 3);
      is("A pattern of tiles", pictures, 45, 80, 0xff0000, 3);
      is("A pattern of tiles, right", pictures, 55, 80, 0x0000ff, 3);

      // As wide drawn as measured, on its baseline
      String font = "{family:['No such font','sans-serif'],size:20,weight:400}";
      JSONObject metrics =
          fonts.measure(
              new JSONObject(
                  "{type:'measure',id:7,font:"
                      + font
                      + ",texts:['HH',' ','','HH HH','\u05e9\u05dc\u05d5\u05dd!']}"));
      JSONArray widths = metrics.getJSONArray("widths");
      double one = widths.getDouble(0), both = widths.getDouble(3), hebrew = widths.getDouble(4);
      check(metrics.getInt("id") == 7 && widths.getDouble(2) == 0, "Metrics: " + metrics);
      near(both, 2 * one + widths.getDouble(1), 0.01, "Words and a space");
      near(metrics.getDouble("capHeight"), 14.2, 0.5, "The height of capitals");
      near(metrics.getDouble("ascent") + metrics.getDouble("descent"), 23.4, 1.5, "A line");
      double[] latin = ink(draw(painter, text("HH HH", font, ""), scale));
      double bearing = latin[0] - 10;
      near(bearing, 1.7, 1, "The left of HH HH");
      near(latin[2], 10 + both - bearing, 1.01 / scale + 0.2, "The right of HH HH");
      near(latin[3], 50, 1.01 / scale, "Its baseline");
      near(latin[1], 50 - metrics.getDouble("capHeight"), 1.01 / scale, "Its top");
      // From right to left, the ! is at the left, and the whole where the measure says
      double[] right =
          ink(draw(painter, text("\u05e9\u05dc\u05d5\u05dd!", font, ",rtl:true"), scale));
      near(right[0], 11.5, 1.8, "The left of a Hebrew word");
      near(right[2], 10 + hebrew - 1.5, 1.8, "The right of a Hebrew word");
      double[] spaced = ink(draw(painter, text("HH", font, ",letterSpacing:10"), scale));
      near(spaced[0], latin[0], 1.01 / scale, "The left of letters 10 apart");
      near(spaced[2], 10 + one + 10 - bearing, 1.01 / scale + 0.2, "Their right");
      double small =
          fonts.font(new JSONObject("{family:['sans-serif'],size:20,smallCaps:true}"))
              .width("hh", false);
      near(small, one * 0.7, 0.05, "Small capitals");
    }
    // Nothing it cannot read stops it
    draw(
        painter,
        "[1,null,{},{o:'pop'},{o:'future'},{o:'fill'},{o:'text',text:'a'},{o:'clip'},{o:'opacity'},{o:'stroke',points:[1],color:[0,0,0,1]},{o:'shadow',rect:[0,0,1e300,1e300],hole:[0,0,1,1],blur:1e300,color:[0,0,0,1]},{o:'gradient',rect:[0,0,9,9],line:[1,1,1,1],stops:[[0,[0,0,0,1]],[1,[0,0,0,1]]]},{o:'tiles',image:'two',rect:[0,0,1,1],tile:[0,0,1,1],step:[2,2],count:[1000000000,1000000000]}]",
        1);
    check(
        SurfacePainter.Images.decode(new JSONObject("{data:'bm90IGFuIGltYWdl'}")) == null
            && SurfacePainter.Images.decode(new JSONObject("{data:'!'}")) == null
            && SurfacePainter.Images.decode(new JSONObject("{data:null}")) == null,
        "Something that is not an image was read");
    images.put("two", null);
  }

  static String text(String text, String font, String more) {
    return "[{o:'text',x:10,y:50,text:'"
        + text
        + "',font:"
        + font
        + ",color:[0,0,0,1]"
        + more
        + "}]";
  }
}
