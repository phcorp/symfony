package org.symfony.gui;

import android.content.Context;
import android.os.Handler;
import android.os.Looper;
import java.io.*;
import java.net.*;
import java.security.SecureRandom;
import java.util.concurrent.*;
import java.util.concurrent.atomic.AtomicInteger;
import org.json.*;

final class HostSession {
  static {
    System.loadLibrary("guiapp");
  }

  static HostSession instance;

  private static native int setIni(byte[] name, byte[] value);

  static native void setForeground(boolean foreground);

  volatile boolean foreground = true;

  private static native int execute(String entry, String address, String token, String temporary);

  final NodeTree tree = new NodeTree();
  /** Those of the thread that reads, which answers `measure`. */
  private final SurfaceFonts fonts = new SurfaceFonts();
  final SurfacePainter.Images images = new SurfacePainter.Images();
  final Handler main = new Handler(Looper.getMainLooper());
  final ExecutorService writes = Executors.newSingleThreadExecutor();
  final AtomicInteger queued = new AtomicInteger();
  volatile Socket peer;
  HostActivity activity;
  JSONObject manifest;
  String error;
  boolean ended;
  boolean closing;
  int columns = 40, rows = 30;
  float cellWidth = 8, cellHeight = 18, scale = 1;
  String appearance = "light";

  void attach(HostActivity activity) {
    this.activity = activity;
    activity.render(null);
    if (error != null) activity.fail(error);
  }

  void detach(HostActivity activity) {
    if (this.activity == activity) this.activity = null;
  }

  void fail(Throwable failure) {
    main.post(
        () -> {
          if (error != null) return;
          error = failure.toString();
          if (activity != null) activity.fail(error);
        });
  }

  static File copy(Context context, String asset, File destination) throws IOException {
    String[] children = context.getAssets().list(asset);
    if (children != null && children.length != 0) {
      if (!destination.isDirectory() && !destination.mkdirs())
        throw new IOException("Cannot create " + destination);
      for (String child : children)
        copy(context, asset + "/" + child, new File(destination, child));
    } else {
      File parent = destination.getParentFile();
      if (!parent.isDirectory() && !parent.mkdirs())
        throw new IOException("Cannot create " + parent);
      try (InputStream input = context.getAssets().open(asset);
          OutputStream output = new FileOutputStream(destination)) {
        byte[] bytes = new byte[32768];
        for (int n; (n = input.read(bytes)) != -1; ) output.write(bytes, 0, n);
      }
    }
    return destination;
  }

  static String read(Context context, String asset) throws IOException {
    try (InputStream input = context.getAssets().open(asset);
        ByteArrayOutputStream output = new ByteArrayOutputStream()) {
      byte[] bytes = new byte[8192];
      for (int n; (n = input.read(bytes)) != -1; ) output.write(bytes, 0, n);
      return new String(output.toByteArray(), java.nio.charset.StandardCharsets.UTF_8);
    }
  }

  static JSONObject parseManifest(String source) throws JSONException {
    JSONObject manifest = new JSONObject(source);
    if (manifest.getInt("manifest") != 1) throw new JSONException("Unsupported manifest version");
    if (!manifest.getJSONObject("launch").getString("mode").equals("embedded"))
      throw new JSONException("Mobile apps require the embedded runtime");
    manifest.getJSONObject("app").getString("id");
    manifest.getJSONObject("app").getString("name");
    return manifest;
  }

  void start(Context context) {
    new Thread(
            () -> {
              try {
                new File(context.getFilesDir(), "host-error.txt").delete();
                manifest = parseManifest(read(context, "app.manifest.json"));
                String digest = read(context, "payload.sha256").trim();
                if (!digest.matches("[0-9a-f]{64}"))
                  throw new IOException("Invalid payload digest");
                File payload = new File(context.getFilesDir(), "gui-payload-" + digest);
                File complete = new File(payload, ".complete");
                if (!complete.isFile()) {
                  copy(context, "payload", payload);
                  if (!complete.createNewFile())
                    throw new IOException("Cannot finish payload installation");
                }
                JSONArray arguments = manifest.getJSONObject("launch").getJSONArray("args");
                for (int i = 0; i < arguments.length(); ++i) {
                  if (arguments.getString(i).startsWith("./app/")) break;
                  if (arguments.getString(i).equals("-d")) {
                    if (++i >= arguments.length()) throw new IOException("Missing PHP INI value");
                    String setting = arguments.getString(i);
                    int equals = setting.indexOf('=');
                    if (equals < 1
                        || setIni(
                                setting
                                    .substring(0, equals)
                                    .getBytes(java.nio.charset.StandardCharsets.UTF_8),
                                setting
                                    .substring(equals + 1)
                                    .getBytes(java.nio.charset.StandardCharsets.UTF_8))
                            != 0) throw new IOException("Cannot configure PHP INI setting");
                  }
                }
                String relative = read(context, "mobile.entry").trim();
                File entry = new File(payload, relative).getCanonicalFile();
                if (!entry.getPath().startsWith(payload.getCanonicalPath() + File.separator)
                    || !entry.isFile()) throw new IOException("Invalid application entry");
                byte[] random = new byte[16];
                new SecureRandom().nextBytes(random);
                StringBuilder hex = new StringBuilder();
                for (byte value : random)
                  hex.append(String.format(java.util.Locale.ROOT, "%02x", value & 255));
                String token = hex.toString();
                try (ServerSocket listener = new ServerSocket()) {
                  listener.bind(new InetSocketAddress(InetAddress.getByName("127.0.0.1"), 0), 4);
                  long deadline = System.nanoTime() + TimeUnit.SECONDS.toNanos(10);
                  String address = "tcp://127.0.0.1:" + listener.getLocalPort();
                  new Thread(
                          () -> {
                            int status =
                                execute(
                                    entry.getPath(),
                                    address,
                                    token,
                                    context.getCacheDir().getPath());
                            main.post(
                                () -> {
                                  ended = true;
                                  if (closing || (status == 0 && peer != null)) {
                                    if (activity != null) {
                                      activity.receipt("host-ended.txt", "PHP session ended\n");
                                      activity.finishAndRemoveTask();
                                    }
                                    android.os.Process.killProcess(android.os.Process.myPid());
                                    return;
                                  }
                                  if ((status != 0 || peer == null) && error == null) {
                                    String detail = "PHP exited with status " + status;
                                    try {
                                      detail +=
                                          "\n"
                                              + new String(
                                                  java.nio.file.Files.readAllBytes(
                                                      new File(context.getCacheDir(), "gui-php.log")
                                                          .toPath()),
                                                  java.nio.charset.StandardCharsets.UTF_8);
                                    } catch (IOException ignored) {
                                    }
                                    fail(new IOException(detail));
                                  }
                                });
                          },
                          "gui-php")
                      .start();
                  accept(listener, token, deadline);
                }
                peer.setSoTimeout(0);
                peer.setTcpNoDelay(true);
                send(
                    new JSONObject()
                        .put("type", "hello")
                        .put("protocol", 1)
                        .put("os", "android")
                        .put("columns", columns)
                        .put("rows", rows)
                        .put("scale", scale)
                        .put("appearance", appearance)
                        .put(
                            "cell",
                            new JSONObject().put("width", cellWidth).put("height", cellHeight))
                        .put(
                            "capabilities",
                            new JSONArray(
                                new String[] {
                                  "appearance",
                                  "surface",
                                  "pointer",
                                  "touch",
                                  "clipboard",
                                  "password",
                                  "number",
                                  "slider"
                                })));
                if (!foreground) setForeground(false);
                while (!peer.isClosed()) {
                  JSONObject message = Frames.read(peer.getInputStream());
                  // Answered here: the application waits for it, also while the interface is busy
                  if ("measure".equals(message.optString("type"))) {
                    send(fonts.measure(message));
                    continue;
                  }
                  if ("resource".equals(message.optString("type"))) {
                    android.graphics.Bitmap image = SurfacePainter.Images.decode(message);
                    main.post(() -> images.put(message.optString("id"), image));
                    continue;
                  }
                  main.post(
                      () -> {
                        try {
                          if ("patch".equals(message.optString("type"))) {
                            java.util.Set<Integer> changed =
                                tree.apply(message.getJSONArray("ops"));
                            if (activity != null) activity.render(changed);
                          } else if (activity != null) activity.message(message);
                        } catch (Exception failure) {
                          fail(failure);
                          close();
                        }
                      });
                }
              } catch (EOFException end) {
                main.post(
                    () -> {
                      ended = true;
                      if (activity != null) activity.ended();
                    });
              } catch (Exception failure) {
                fail(failure);
              } finally {
                close();
              }
            },
            "gui-host")
        .start();
  }

  /**
   * Waits for PHP. Any application can connect: each client has its own thread and 2 seconds, and
   * none keeps the place of PHP, which authenticates at once.
   */
  private void accept(ServerSocket listener, String token, long deadline) throws IOException {
    java.util.ArrayDeque<Socket> candidates = new java.util.ArrayDeque<>();
    try {
      while (peer == null) {
        long remaining = TimeUnit.NANOSECONDS.toMillis(deadline - System.nanoTime());
        if (remaining <= 0)
          throw new SocketTimeoutException("PHP did not authenticate within 10 seconds");
        listener.setSoTimeout((int) remaining);
        Socket candidate;
        try {
          candidate = listener.accept();
        } catch (SocketException closed) {
          // By the one that authenticated
          if (peer != null) return;
          throw closed;
        } catch (SocketTimeoutException late) {
          continue;
        }
        candidates.add(candidate);
        if (candidates.size() > 8) discard(candidates.remove());
        new Thread(
                () -> {
                  boolean accepted = false;
                  try {
                    accepted = authenticates(candidate, token);
                  } catch (IOException | JSONException refused) {
                    // Closed below
                  }
                  synchronized (this) {
                    if (accepted && peer == null) peer = candidate;
                  }
                  if (peer == candidate) discard(listener);
                  else discard(candidate);
                },
                "gui-auth")
            .start();
      }
    } finally {
      for (Socket candidate : candidates) if (candidate != peer) discard(candidate);
    }
  }

  static boolean authenticates(Socket candidate, String token) throws IOException, JSONException {
    long until = System.nanoTime() + TimeUnit.SECONDS.toNanos(2);
    InputStream input =
        new FilterInputStream(candidate.getInputStream()) {
          // The time of all reads together, where the one of a socket is of each
          @Override
          public int read(byte[] bytes, int start, int count) throws IOException {
            long left = TimeUnit.NANOSECONDS.toMillis(until - System.nanoTime());
            if (left <= 0) throw new SocketTimeoutException();
            candidate.setSoTimeout((int) left);
            return super.read(bytes, start, count);
          }

          @Override
          public int read() throws IOException {
            byte[] one = new byte[1];
            return read(one, 0, 1) < 1 ? -1 : one[0] & 255;
          }
        };
    JSONObject auth = Frames.read(input, 4096);
    return "auth".equals(auth.optString("type"))
        && auth.optInt("protocol") == 1
        && Frames.matches(auth.optString("token"), token);
  }

  private static void discard(Closeable socket) {
    try {
      socket.close();
    } catch (IOException ignored) {
    }
  }

  void send(JSONObject message) {
    if (peer == null || peer.isClosed()) return;
    byte[] payload = message.toString().getBytes(java.nio.charset.StandardCharsets.UTF_8);
    int pending = queued.addAndGet(payload.length + 4);
    if (pending > Frames.LIMIT) {
      queued.addAndGet(-payload.length - 4);
      fail(new IOException("Host write buffer exceeded 16 MiB"));
      close();
      return;
    }
    writes.execute(
        () -> {
          try {
            java.io.DataOutputStream output = new java.io.DataOutputStream(peer.getOutputStream());
            output.writeInt(payload.length);
            output.write(payload);
            output.flush();
          } catch (IOException failure) {
            if (!ended) fail(failure);
            close();
          } finally {
            queued.addAndGet(-payload.length - 4);
          }
        });
  }

  void event(int node, String name, Object value) {
    try {
      JSONObject message =
          new JSONObject().put("type", "event").put("node", node).put("name", name);
      if (value != null) message.put("value", value);
      send(message);
    } catch (JSONException failure) {
      fail(failure);
    }
  }

  void close() {
    setForeground(true);
    Socket socket = peer;
    if (socket != null)
      try {
        socket.close();
      } catch (IOException ignored) {
      }
  }
}
