package com.paygateway.smslistener;

import android.Manifest;
import android.content.Context;
import android.content.Intent;
import android.content.IntentFilter;
import android.content.SharedPreferences;
import android.content.pm.PackageManager;
import android.database.Cursor;
import android.graphics.Color;
import android.graphics.drawable.GradientDrawable;
import android.net.Uri;
import android.os.BatteryManager;
import android.os.Build;
import android.os.Bundle;
import android.os.Handler;
import android.os.Looper;
import android.provider.Settings;
import android.widget.Button;
import android.widget.EditText;
import android.widget.LinearLayout;
import android.widget.TextView;
import android.widget.Toast;
import androidx.annotation.NonNull;
import androidx.appcompat.app.AppCompatActivity;
import androidx.core.app.ActivityCompat;
import androidx.core.content.ContextCompat;
import org.json.JSONObject;

import java.text.SimpleDateFormat;
import java.util.Date;
import java.util.Locale;

public class MainActivity extends AppCompatActivity {

    private static final int PERMISSION_REQ_CODE = 101;
    private static final int HEARTBEAT_INTERVAL_MS = 25000; // 25 seconds heartbeat loop

    private TextView tvPermissionStatus;
    private Button btnGrantPermissions;
    private Button btnSyncRecentSms;

    private EditText etServerUrl;
    private EditText etBearerToken;

    private LinearLayout boxConnectionStatus;
    private TextView tvConnectionStatus;
    private TextView tvDeviceStatusMeta;

    private Button btnSaveSettings;
    private Button btnConnectServer;
    private Button btnDisconnectServer;
    private Button btnRefreshStatus;

    private EditText etTestSender;
    private EditText etTestSms;
    private Button btnSendTestPayload;

    private SharedPreferences prefs;
    private final Handler heartbeatHandler = new Handler(Looper.getMainLooper());
    private boolean isConnectedToServer = false;

    private final Runnable heartbeatRunnable = new Runnable() {
        @Override
        public void run() {
            if (isConnectedToServer) {
                sendHeartbeatPing();
                heartbeatHandler.postDelayed(this, HEARTBEAT_INTERVAL_MS);
            }
        }
    };

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        setContentView(R.layout.activity_main);

        prefs = getSharedPreferences(SmsBroadcastReceiver.PREF_NAME, Context.MODE_PRIVATE);

        initViews();
        loadSavedSettings();
        checkPermissions();
        setupListeners();
    }

    private void initViews() {
        tvPermissionStatus = findViewById(R.id.tvPermissionStatus);
        btnGrantPermissions = findViewById(R.id.btnGrantPermissions);
        btnSyncRecentSms = findViewById(R.id.btnSyncRecentSms);

        etServerUrl = findViewById(R.id.etServerUrl);
        etBearerToken = findViewById(R.id.etBearerToken);

        boxConnectionStatus = findViewById(R.id.boxConnectionStatus);
        tvConnectionStatus = findViewById(R.id.tvConnectionStatus);
        tvDeviceStatusMeta = findViewById(R.id.tvDeviceStatusMeta);

        btnSaveSettings = findViewById(R.id.btnSaveSettings);
        btnConnectServer = findViewById(R.id.btnConnectServer);
        btnDisconnectServer = findViewById(R.id.btnDisconnectServer);
        btnRefreshStatus = findViewById(R.id.btnRefreshStatus);

        etTestSender = findViewById(R.id.etTestSender);
        etTestSms = findViewById(R.id.etTestSms);
        btnSendTestPayload = findViewById(R.id.btnSendTestPayload);

        updateDeviceMetaDisplay();
    }

    private void loadSavedSettings() {
        String savedUrl = prefs.getString(SmsBroadcastReceiver.KEY_SERVER_URL, "http://151.158.0.1/bkash/index.php");
        String savedToken = prefs.getString(SmsBroadcastReceiver.KEY_BEARER_TOKEN, "BKASH_PERSONAL_2026_SECRET_KEY");

        etServerUrl.setText(savedUrl);
        etBearerToken.setText(savedToken);
    }

    private void checkPermissions() {
        boolean hasReceive = ContextCompat.checkSelfPermission(this, Manifest.permission.RECEIVE_SMS) == PackageManager.PERMISSION_GRANTED;
        boolean hasRead = ContextCompat.checkSelfPermission(this, Manifest.permission.READ_SMS) == PackageManager.PERMISSION_GRANTED;

        if (hasReceive && hasRead) {
            tvPermissionStatus.setText("SMS read/receive: Granted");
            tvPermissionStatus.setTextColor(Color.parseColor("#15803d"));
        } else {
            tvPermissionStatus.setText("SMS read/receive: Not Granted");
            tvPermissionStatus.setTextColor(Color.parseColor("#dc2626"));
        }
    }

    private void requestSmsPermissions() {
        ActivityCompat.requestPermissions(this,
                new String[]{Manifest.permission.RECEIVE_SMS, Manifest.permission.READ_SMS},
                PERMISSION_REQ_CODE);
    }

    private void setupListeners() {
        btnGrantPermissions.setOnClickListener(v -> requestSmsPermissions());

        btnSaveSettings.setOnClickListener(v -> saveSettings(true));

        btnConnectServer.setOnClickListener(v -> connectToServer(true));

        btnDisconnectServer.setOnClickListener(v -> disconnectFromServer());

        btnRefreshStatus.setOnClickListener(v -> connectToServer(true));

        btnSyncRecentSms.setOnClickListener(v -> syncRecentSmsFromInbox());

        btnSendTestPayload.setOnClickListener(v -> sendTestPayload());
    }

    private void saveSettings(boolean showToast) {
        String url = etServerUrl.getText().toString().trim();
        String token = etBearerToken.getText().toString().trim();

        if (url.isEmpty()) {
            Toast.makeText(this, "Please enter a valid Server URL", Toast.LENGTH_SHORT).show();
            return;
        }

        prefs.edit()
                .putString(SmsBroadcastReceiver.KEY_SERVER_URL, url)
                .putString(SmsBroadcastReceiver.KEY_BEARER_TOKEN, token)
                .apply();

        if (showToast) {
            Toast.makeText(this, "Server settings saved successfully", Toast.LENGTH_SHORT).show();
        }
    }

    /**
     * Connect to server and initiate live heartbeat ping
     */
    private void connectToServer(boolean showToast) {
        saveSettings(false);

        String url = etServerUrl.getText().toString().trim();
        String token = etBearerToken.getText().toString().trim();

        tvConnectionStatus.setText("Connecting to server...");
        setConnectionBoxStyle(false);

        String deviceId = getAppDeviceId();
        String deviceName = getDeviceName();
        String model = Build.MODEL;
        int battery = getBatteryLevel();
        boolean isCharging = isBatteryCharging();

        ApiManager.getInstance().testConnection(url, token, deviceId, deviceName, model, battery, isCharging, new ApiManager.ApiCallback() {
            @Override
            public void onSuccess(String responseBody, JSONObject json) {
                isConnectedToServer = true;
                tvConnectionStatus.setText("Connection status: Connected to server (ONLINE)");
                setConnectionBoxStyle(true);

                String timeNow = new SimpleDateFormat("HH:mm:ss", Locale.getDefault()).format(new Date());
                tvDeviceStatusMeta.setText("Device: " + deviceName + " | Battery: " + battery + "%" + (isCharging ? " ⚡" : "") + " | Active at " + timeNow);

                // Start or refresh heartbeat timer
                heartbeatHandler.removeCallbacks(heartbeatRunnable);
                heartbeatHandler.postDelayed(heartbeatRunnable, HEARTBEAT_INTERVAL_MS);

                if (showToast) {
                    Toast.makeText(MainActivity.this, "Server & Device: ONLINE", Toast.LENGTH_SHORT).show();
                }
            }

            @Override
            public void onError(String errorMessage) {
                isConnectedToServer = false;
                heartbeatHandler.removeCallbacks(heartbeatRunnable);
                tvConnectionStatus.setText("Connection status: Disconnected / Server Error");
                tvDeviceStatusMeta.setText("Error: " + errorMessage);
                setConnectionBoxStyle(false);

                if (showToast) {
                    Toast.makeText(MainActivity.this, errorMessage, Toast.LENGTH_LONG).show();
                }
            }
        });
    }

    /**
     * Send periodic heartbeat ping
     */
    private void sendHeartbeatPing() {
        if (!isConnectedToServer) return;

        String url = etServerUrl.getText().toString().trim();
        String token = etBearerToken.getText().toString().trim();
        String deviceId = getAppDeviceId();
        String deviceName = getDeviceName();
        String model = Build.MODEL;
        int battery = getBatteryLevel();
        boolean isCharging = isBatteryCharging();

        ApiManager.getInstance().testConnection(url, token, deviceId, deviceName, model, battery, isCharging, new ApiManager.ApiCallback() {
            @Override
            public void onSuccess(String responseBody, JSONObject json) {
                String timeNow = new SimpleDateFormat("HH:mm:ss", Locale.getDefault()).format(new Date());
                tvDeviceStatusMeta.setText("Device: " + deviceName + " | Battery: " + battery + "%" + (isCharging ? " ⚡" : "") + " | Pinged at " + timeNow);
            }

            @Override
            public void onError(String errorMessage) {
                // If ping fails, mark disconnected
                isConnectedToServer = false;
                tvConnectionStatus.setText("Connection status: Server Disconnected / Offline");
                tvDeviceStatusMeta.setText("Heartbeat failed: " + errorMessage);
                setConnectionBoxStyle(false);
            }
        });
    }

    /**
     * Explicitly disconnect from server
     */
    private void disconnectFromServer() {
        isConnectedToServer = false;
        heartbeatHandler.removeCallbacks(heartbeatRunnable);

        String url = etServerUrl.getText().toString().trim();
        String token = etBearerToken.getText().toString().trim();
        String deviceId = getAppDeviceId();

        tvConnectionStatus.setText("Connection status: Disconnected from server (OFFLINE)");
        tvDeviceStatusMeta.setText("Listener stopped | Device marked OFFLINE on server");
        setConnectionBoxStyle(false);

        ApiManager.getInstance().disconnect(url, token, deviceId, new ApiManager.ApiCallback() {
            @Override
            public void onSuccess(String responseBody, JSONObject json) {
                Toast.makeText(MainActivity.this, "Disconnected: Server marked device OFFLINE", Toast.LENGTH_SHORT).show();
            }

            @Override
            public void onError(String errorMessage) {
                Toast.makeText(MainActivity.this, "Disconnected locally", Toast.LENGTH_SHORT).show();
            }
        });
    }

    private void updateDeviceMetaDisplay() {
        String deviceName = getDeviceName();
        int battery = getBatteryLevel();
        boolean isCharging = isBatteryCharging();
        tvDeviceStatusMeta.setText("Device: " + deviceName + " | Battery: " + battery + "%" + (isCharging ? " ⚡" : "") + " | Status: Idle");
    }

    private String getAppDeviceId() {
        String id = Settings.Secure.getString(getContentResolver(), Settings.Secure.ANDROID_ID);
        if (id == null || id.isEmpty()) {
            id = Build.SERIAL != null ? Build.SERIAL : "android_gateway_device";
        }
        return id;
    }

    private String getDeviceName() {
        String manufacturer = Build.MANUFACTURER != null ? Build.MANUFACTURER : "";
        String model = Build.MODEL != null ? Build.MODEL : "Android Device";
        if (model.toLowerCase().startsWith(manufacturer.toLowerCase())) {
            return capitalize(model);
        }
        return capitalize(manufacturer) + " " + model;
    }

    private String capitalize(String s) {
        if (s == null || s.isEmpty()) return "";
        return Character.toUpperCase(s.charAt(0)) + s.substring(1);
    }

    private int getBatteryLevel() {
        try {
            BatteryManager bm = (BatteryManager) getSystemService(Context.BATTERY_SERVICE);
            if (bm != null) {
                return bm.getIntProperty(BatteryManager.BATTERY_PROPERTY_CAPACITY);
            }
        } catch (Exception ignored) {}
        return 100;
    }

    private boolean isBatteryCharging() {
        try {
            IntentFilter ifilter = new IntentFilter(Intent.ACTION_BATTERY_CHANGED);
            Intent batteryStatus = registerReceiver(null, ifilter);
            if (batteryStatus != null) {
                int status = batteryStatus.getIntExtra(BatteryManager.EXTRA_STATUS, -1);
                return status == BatteryManager.BATTERY_STATUS_CHARGING || status == BatteryManager.BATTERY_STATUS_FULL;
            }
        } catch (Exception ignored) {}
        return false;
    }

    private void setConnectionBoxStyle(boolean isConnected) {
        GradientDrawable drawable = new GradientDrawable();
        drawable.setShape(GradientDrawable.RECTANGLE);
        drawable.setCornerRadius(16);
        drawable.setColor(Color.WHITE);

        if (isConnected) {
            drawable.setStroke(3, Color.parseColor("#22c55e"));
            tvConnectionStatus.setTextColor(Color.parseColor("#15803d"));
        } else {
            drawable.setStroke(3, Color.parseColor("#ef4444"));
            tvConnectionStatus.setTextColor(Color.parseColor("#dc2626"));
        }
        boxConnectionStatus.setBackground(drawable);
    }

    private void sendTestPayload() {
        saveSettings(false);

        String url = etServerUrl.getText().toString().trim();
        String token = etBearerToken.getText().toString().trim();
        String sender = etTestSender.getText().toString().trim();
        String sms = etTestSms.getText().toString().trim();

        if (sms.isEmpty()) {
            Toast.makeText(this, "Test SMS payload is empty", Toast.LENGTH_SHORT).show();
            return;
        }

        Toast.makeText(this, "Sending test payload to server...", Toast.LENGTH_SHORT).show();

        String deviceId = getAppDeviceId();
        String deviceName = getDeviceName();
        String model = Build.MODEL;
        int battery = getBatteryLevel();
        boolean isCharging = isBatteryCharging();

        ApiManager.getInstance().sendSmsPayload(url, token, sender, sms, deviceId, deviceName, model, battery, isCharging, new ApiManager.ApiCallback() {
            @Override
            public void onSuccess(String responseBody, JSONObject json) {
                String match = json.optString("billing_match", "N/A");
                String status = json.optString("payment_status", "UNKNOWN");
                String note = json.optString("result_note", "");
                Toast.makeText(MainActivity.this, "Payload Processed!\nStatus: " + status + " (" + match + ")\n" + note, Toast.LENGTH_LONG).show();
            }

            @Override
            public void onError(String errorMessage) {
                Toast.makeText(MainActivity.this, "Failed: " + errorMessage, Toast.LENGTH_LONG).show();
            }
        });
    }

    private void syncRecentSmsFromInbox() {
        if (ContextCompat.checkSelfPermission(this, Manifest.permission.READ_SMS) != PackageManager.PERMISSION_GRANTED) {
            Toast.makeText(this, "SMS Permission not granted!", Toast.LENGTH_SHORT).show();
            requestSmsPermissions();
            return;
        }

        String url = etServerUrl.getText().toString().trim();
        String token = etBearerToken.getText().toString().trim();

        String deviceId = getAppDeviceId();
        String deviceName = getDeviceName();
        String model = Build.MODEL;
        int battery = getBatteryLevel();
        boolean isCharging = isBatteryCharging();

        int syncedCount = 0;
        try {
            Uri inboxUri = Uri.parse("content://sms/inbox");
            Cursor cursor = getContentResolver().query(inboxUri, new String[]{"address", "body", "date"}, null, null, "date DESC LIMIT 30");

            if (cursor != null) {
                while (cursor.moveToNext()) {
                    String address = cursor.getString(0);
                    String body = cursor.getString(1);

                    if (body != null) {
                        String lowerBody = body.toLowerCase();
                        String lowerAddr = address != null ? address.toLowerCase() : "";

                        if (lowerAddr.contains("bkash") || lowerAddr.contains("16247") ||
                            lowerAddr.contains("nagad") || lowerAddr.contains("16167") ||
                            (lowerBody.contains("received") && lowerBody.contains("trxid"))) {

                            syncedCount++;
                            ApiManager.getInstance().sendSmsPayload(url, token, address, body, deviceId, deviceName, model, battery, isCharging, null);
                        }
                    }
                }
                cursor.close();
            }

            Toast.makeText(this, "Synced " + syncedCount + " recent payment SMS to server", Toast.LENGTH_SHORT).show();
        } catch (Exception e) {
            Toast.makeText(this, "Sync error: " + e.getMessage(), Toast.LENGTH_LONG).show();
        }
    }

    @Override
    protected void onDestroy() {
        super.onDestroy();
        heartbeatHandler.removeCallbacks(heartbeatRunnable);
    }

    @Override
    public void onRequestPermissionsResult(int requestCode, @NonNull String[] permissions, @NonNull int[] grantResults) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults);
        if (requestCode == PERMISSION_REQ_CODE) {
            checkPermissions();
        }
    }
}
