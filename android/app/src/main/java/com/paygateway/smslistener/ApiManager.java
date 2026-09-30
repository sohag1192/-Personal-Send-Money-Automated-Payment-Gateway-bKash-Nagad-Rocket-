package com.paygateway.smslistener;

import android.os.Handler;
import android.os.Looper;
import org.json.JSONObject;
import java.io.IOException;
import java.util.concurrent.TimeUnit;
import okhttp3.Call;
import okhttp3.Callback;
import okhttp3.MediaType;
import okhttp3.OkHttpClient;
import okhttp3.Request;
import okhttp3.RequestBody;
import okhttp3.Response;

public class ApiManager {

    private static ApiManager instance;
    private final OkHttpClient client;
    private final Handler mainHandler;
    private static final MediaType JSON = MediaType.get("application/json; charset=utf-8");

    public interface ApiCallback {
        void onSuccess(String responseBody, JSONObject json);
        void onError(String errorMessage);
    }

    private ApiManager() {
        client = new OkHttpClient.Builder()
                .connectTimeout(15, TimeUnit.SECONDS)
                .readTimeout(15, TimeUnit.SECONDS)
                .writeTimeout(15, TimeUnit.SECONDS)
                .build();
        mainHandler = new Handler(Looper.getMainLooper());
    }

    public static synchronized ApiManager getInstance() {
        if (instance == null) {
            instance = new ApiManager();
        }
        return instance;
    }

    /**
     * Backward-compatible test connection
     */
    public void testConnection(String serverUrl, String bearerToken, ApiCallback callback) {
        testConnection(serverUrl, bearerToken, "", "", "", 100, false, callback);
    }

    /**
     * Test connection to server / Send Heartbeat with device details
     */
    public void testConnection(String serverUrl, String bearerToken, String deviceId, String deviceName, String model, int battery, boolean isCharging, ApiCallback callback) {
        if (serverUrl == null || serverUrl.trim().isEmpty()) {
            if (callback != null) callback.onError("Server URL is empty");
            return;
        }

        try {
            JSONObject payload = new JSONObject();
            payload.put("action", "ping");
            payload.put("device_id", deviceId != null ? deviceId : "");
            payload.put("device_name", deviceName != null ? deviceName : "");
            payload.put("model", model != null ? model : "");
            payload.put("battery", battery);
            payload.put("charging", isCharging ? 1 : 0);

            RequestBody body = RequestBody.create(payload.toString(), JSON);

            Request request = new Request.Builder()
                    .url(serverUrl.trim())
                    .header("Authorization", "Bearer " + bearerToken.trim())
                    .header("Content-Type", "application/json")
                    .header("Accept", "application/json")
                    .post(body)
                    .build();

            client.newCall(request).enqueue(new Callback() {
                @Override
                public void onFailure(Call call, IOException e) {
                    mainHandler.post(() -> {
                        if (callback != null) callback.onError("Connection failed: " + e.getMessage());
                    });
                }

                @Override
                public void onResponse(Call call, Response response) throws IOException {
                    final String respBody = response.body() != null ? response.body().string() : "";
                    final boolean isSuccessful = response.isSuccessful();

                    mainHandler.post(() -> {
                        if (isSuccessful) {
                            try {
                                JSONObject json = new JSONObject(respBody);
                                if (callback != null) callback.onSuccess(respBody, json);
                            } catch (Exception e) {
                                if (callback != null) callback.onSuccess(respBody, new JSONObject());
                            }
                        } else {
                            if (callback != null) callback.onError("HTTP Error " + response.code() + ": " + respBody);
                        }
                    });
                }
            });
        } catch (Exception e) {
            if (callback != null) callback.onError("Invalid URL or configuration: " + e.getMessage());
        }
    }

    /**
     * Send Disconnect action to mark device OFFLINE on server
     */
    public void disconnect(String serverUrl, String bearerToken, String deviceId, ApiCallback callback) {
        if (serverUrl == null || serverUrl.trim().isEmpty()) {
            if (callback != null) callback.onError("Server URL is empty");
            return;
        }

        try {
            JSONObject payload = new JSONObject();
            payload.put("action", "disconnect");
            payload.put("device_id", deviceId != null ? deviceId : "");

            RequestBody body = RequestBody.create(payload.toString(), JSON);

            Request request = new Request.Builder()
                    .url(serverUrl.trim())
                    .header("Authorization", "Bearer " + bearerToken.trim())
                    .header("Content-Type", "application/json")
                    .header("Accept", "application/json")
                    .post(body)
                    .build();

            client.newCall(request).enqueue(new Callback() {
                @Override
                public void onFailure(Call call, IOException e) {
                    mainHandler.post(() -> {
                        if (callback != null) callback.onError("Disconnect request failed: " + e.getMessage());
                    });
                }

                @Override
                public void onResponse(Call call, Response response) throws IOException {
                    final String respBody = response.body() != null ? response.body().string() : "";
                    final boolean isSuccessful = response.isSuccessful();

                    mainHandler.post(() -> {
                        if (isSuccessful) {
                            try {
                                JSONObject json = new JSONObject(respBody);
                                if (callback != null) callback.onSuccess(respBody, json);
                            } catch (Exception e) {
                                if (callback != null) callback.onSuccess(respBody, new JSONObject());
                            }
                        } else {
                            if (callback != null) callback.onError("Disconnect Error (" + response.code() + "): " + respBody);
                        }
                    });
                }
            });
        } catch (Exception e) {
            if (callback != null) callback.onError("Disconnect error: " + e.getMessage());
        }
    }

    /**
     * Backward-compatible send SMS payload
     */
    public void sendSmsPayload(String serverUrl, String bearerToken, String sender, String smsText, ApiCallback callback) {
        sendSmsPayload(serverUrl, bearerToken, sender, smsText, "", "", "", 100, false, callback);
    }

    /**
     * Send SMS payload (live received or simulated test) along with device heartbeat info
     */
    public void sendSmsPayload(String serverUrl, String bearerToken, String sender, String smsText, String deviceId, String deviceName, String model, int battery, boolean isCharging, ApiCallback callback) {
        if (serverUrl == null || serverUrl.trim().isEmpty()) {
            if (callback != null) callback.onError("Server URL is empty");
            return;
        }

        try {
            JSONObject payload = new JSONObject();
            payload.put("sender", sender);
            payload.put("sms", smsText);
            payload.put("timestamp", System.currentTimeMillis());
            if (deviceId != null && !deviceId.isEmpty()) payload.put("device_id", deviceId);
            if (deviceName != null && !deviceName.isEmpty()) payload.put("device_name", deviceName);
            if (model != null && !model.isEmpty()) payload.put("model", model);
            payload.put("battery", battery);
            payload.put("charging", isCharging ? 1 : 0);

            RequestBody body = RequestBody.create(payload.toString(), JSON);

            Request request = new Request.Builder()
                    .url(serverUrl.trim())
                    .header("Authorization", "Bearer " + bearerToken.trim())
                    .header("Content-Type", "application/json")
                    .header("Accept", "application/json")
                    .post(body)
                    .build();

            client.newCall(request).enqueue(new Callback() {
                @Override
                public void onFailure(Call call, IOException e) {
                    mainHandler.post(() -> {
                        if (callback != null) callback.onError("Failed to post SMS: " + e.getMessage());
                    });
                }

                @Override
                public void onResponse(Call call, Response response) throws IOException {
                    final String respStr = response.body() != null ? response.body().string() : "";
                    final boolean isSuccess = response.isSuccessful();

                    mainHandler.post(() -> {
                        if (isSuccess) {
                            try {
                                JSONObject json = new JSONObject(respStr);
                                if (callback != null) callback.onSuccess(respStr, json);
                            } catch (Exception e) {
                                if (callback != null) callback.onSuccess(respStr, new JSONObject());
                            }
                        } else {
                            if (callback != null) callback.onError("Server Error (" + response.code() + "): " + respStr);
                        }
                    });
                }
            });
        } catch (Exception e) {
            if (callback != null) callback.onError("Payload Error: " + e.getMessage());
        }
    }
}
