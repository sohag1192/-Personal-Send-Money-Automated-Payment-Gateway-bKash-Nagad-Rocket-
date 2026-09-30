package com.paygateway.smslistener;

import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.os.Bundle;
import android.telephony.SmsMessage;
import android.util.Log;
import org.json.JSONObject;

public class SmsBroadcastReceiver extends BroadcastReceiver {

    private static final String TAG = "SmsBroadcastReceiver";
    public static final String PREF_NAME = "PaymentGatewaySettings";
    public static final String KEY_SERVER_URL = "server_url";
    public static final String KEY_BEARER_TOKEN = "bearer_token";

    @Override
    public void onReceive(Context context, Intent intent) {
        if (!"android.provider.Telephony.SMS_RECEIVED".equals(intent.getAction())) {
            return;
        }

        Bundle bundle = intent.getExtras();
        if (bundle == null) return;

        Object[] pdus = (Object[]) bundle.get("pdus");
        if (pdus == null || pdus.length == 0) return;

        String format = bundle.getString("format");
        StringBuilder fullBody = new StringBuilder();
        String sender = "";

        for (Object pdu : pdus) {
            SmsMessage message;
            if (android.os.Build.VERSION.SDK_INT >= android.os.Build.VERSION_CODES.M) {
                message = SmsMessage.createFromPdu((byte[]) pdu, format);
            } else {
                message = SmsMessage.createFromPdu((byte[]) pdu);
            }

            if (message != null) {
                sender = message.getDisplayOriginatingAddress();
                fullBody.append(message.getMessageBody());
            }
        }

        String smsText = fullBody.toString();
        Log.d(TAG, "Incoming SMS from " + sender + ": " + smsText);

        // Filter: Check if SMS is from bKash, Nagad, Rocket, Upay or contains payment keywords
        if (isPaymentSms(sender, smsText)) {
            forwardSmsToServer(context, sender, smsText);
        }
    }

    /**
     * Detection filter for bKash, Nagad, Rocket, Upay SMS
     */
    private boolean isPaymentSms(String sender, String body) {
        String lowerSender = sender.toLowerCase();
        String lowerBody = body.toLowerCase();

        boolean senderMatch = lowerSender.contains("bkash") ||
                              lowerSender.contains("16247") ||
                              lowerSender.contains("nagad") ||
                              lowerSender.contains("16167") ||
                              lowerSender.contains("rocket") ||
                              lowerSender.contains("16216") ||
                              lowerSender.contains("upay");

        boolean keywordMatch = (lowerBody.contains("received tk") || lowerBody.contains("received") || lowerBody.contains("cash in")) &&
                               (lowerBody.contains("trxid") || lowerBody.contains("txnid"));

        return senderMatch || keywordMatch;
    }

    private void forwardSmsToServer(Context context, String sender, String smsText) {
        SharedPreferences prefs = context.getSharedPreferences(PREF_NAME, Context.MODE_PRIVATE);
        String serverUrl = prefs.getString(KEY_SERVER_URL, "");
        String bearerToken = prefs.getString(KEY_BEARER_TOKEN, "");

        if (serverUrl.isEmpty() || bearerToken.isEmpty()) {
            Log.e(TAG, "Server URL or Token not configured in SharedPreferences");
            return;
        }

        Log.i(TAG, "Forwarding payment SMS to " + serverUrl);

        String deviceId = android.provider.Settings.Secure.getString(context.getContentResolver(), android.provider.Settings.Secure.ANDROID_ID);
        if (deviceId == null || deviceId.isEmpty()) {
            deviceId = android.os.Build.SERIAL != null ? android.os.Build.SERIAL : "android_gateway_device";
        }
        String deviceName = android.os.Build.MANUFACTURER + " " + android.os.Build.MODEL;
        String model = android.os.Build.MODEL;
        int battery = 100;
        try {
            android.os.BatteryManager bm = (android.os.BatteryManager) context.getSystemService(Context.BATTERY_SERVICE);
            if (bm != null) {
                battery = bm.getIntProperty(android.os.BatteryManager.BATTERY_PROPERTY_CAPACITY);
            }
        } catch (Exception ignored) {}

        ApiManager.getInstance().sendSmsPayload(serverUrl, bearerToken, sender, smsText, deviceId, deviceName, model, battery, false, new ApiManager.ApiCallback() {
            @Override
            public void onSuccess(String responseBody, JSONObject json) {
                Log.i(TAG, "Successfully synced SMS to server: " + responseBody);
            }

            @Override
            public void onError(String errorMessage) {
                Log.e(TAG, "Error syncing SMS to server: " + errorMessage);
            }
        });
    }
}
