import React, { useState } from "react";
import {
  View,
  Text,
  TextInput,
  TouchableOpacity,
  StyleSheet,
  Alert,
  KeyboardAvoidingView,
  Platform,
  ScrollView,
  ActivityIndicator,
  Image,
} from "react-native";
import { useRouter } from "expo-router";
import { useDispatch } from "react-redux";
import api from "@/api/api";
import { permissionApi } from "@/api/permissionApi";
import { Ionicons } from "@expo/vector-icons";
import * as Notifications from "expo-notifications";
import Constants from "expo-constants";
import { setUser } from "@/reducers/userSlice";
import { setPermissions } from "@/reducers/permissionsSlice";

export default function LoginScreen() {
  const router = useRouter();
  const dispatch = useDispatch();
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [loading, setLoading] = useState(false);
  const [showPassword, setShowPassword] = useState(false);
  const [errorMessage, setErrorMessage] = useState("");
  const [emailError, setEmailError] = useState(false);
  const [passwordError, setPasswordError] = useState(false);

  const handleLogin = async () => {
    // Clear previous errors
    setErrorMessage("");
    setEmailError(false);
    setPasswordError(false);

    // Validate inputs
    if (!email || !password) {
      setErrorMessage("Vui lòng nhập đầy đủ email và mật khẩu");
      if (!email) setEmailError(true);
      if (!password) setPasswordError(true);
      return;
    }

    setLoading(true);

    try {
      // Get push token if available
      let fcmToken = null;
      try {
        const projectId = Constants.expoConfig?.extra?.eas?.projectId;
        const tokenData = await Notifications.getExpoPushTokenAsync(
          projectId ? { projectId } : undefined
        );
        fcmToken = tokenData.data;
      } catch (error) {
        console.log("Could not get push token:", error);
      }

      const response = await api.post("/login", {
        email,
        password,
        fcm_token: fcmToken,
      });

      if (response.data.status === "success") {
        const userData = response.data.data.user;

        // Save user to Redux
        dispatch(
          setUser({
            id: userData.id?.toString() || null,
            name: userData.name || null,
            email: userData.email || null,
            role: userData.role || null,
            phone: userData.phone || null,
            token: userData.token || null,
            password: null,
            owner: userData.owner || false,
            roles: userData.roles || [],
          })
        );

        // Get user permissions and save to Redux
        try {
          const permissionsResponse = await permissionApi.getMyPermissions();
          const permissions: string[] = permissionsResponse.success
            ? permissionsResponse.data || []
            : [];

          // Save permissions to Redux
          dispatch(setPermissions(permissions));

          // Redirect to tabs layout (main app)
          router.replace("/(tabs)");
        } catch (error) {
          console.error("Error getting permissions:", error);
          // Fallback: clear permissions and redirect
          dispatch(setPermissions([]));
          // Redirect to tabs layout
          router.replace("/(tabs)/projects");
        }
      } else {
        setErrorMessage(response.data.message || "Đăng nhập thất bại");
        setEmailError(true);
        setPasswordError(true);
      }
    } catch (error: any) {
      // Parse error and provide specific feedback
      const errorMsg = error.response?.data?.message;

      if (error.code === 'ECONNABORTED' || error.message === 'Network Error') {
        setErrorMessage("Không thể kết nối đến máy chủ. Vui lòng kiểm tra kết nối mạng.");
      } else if (errorMsg) {
        // Ưu tiên hiển thị message từ backend
        setErrorMessage(errorMsg);
        // Đánh dấu field error nếu là lỗi authentication
        if (error.response?.status === 401) {
          setEmailError(true);
          setPasswordError(true);
        }
      } else if (error.response?.status === 401) {
        setErrorMessage("Email hoặc mật khẩu không đúng. Vui lòng thử lại.");
        setEmailError(true);
        setPasswordError(true);
      } else if (error.response?.status === 403) {
        setErrorMessage("Tài khoản đã bị khóa. Vui lòng liên hệ quản trị viên.");
      } else if (error.response?.status >= 500) {
        setErrorMessage("Lỗi hệ thống. Vui lòng thử lại sau.");
      } else {
        setErrorMessage("Đăng nhập thất bại. Vui lòng thử lại.");
      }
    } finally {
      setLoading(false);
    }
  };

  return (
    <KeyboardAvoidingView
      style={styles.container}
      behavior={Platform.OS === "ios" ? "padding" : "height"}
    >
      <ScrollView
        contentContainerStyle={styles.scrollContent}
        keyboardShouldPersistTaps="handled"
      >
        <View style={styles.content}>
          <View style={styles.header}>
            <Image
              source={require("../assets/splash.png")}
              style={styles.logo}
              resizeMode="contain"
            />
            <Text style={styles.title}>Annha Smart Management</Text>
            <Text style={styles.subtitle}>
              Nền tảng quản lý thi công chuyên nghiệp
            </Text>
          </View>

          <View style={styles.form}>
            <View style={styles.inputGroup}>
              <Text style={styles.label}>Email</Text>
              <View style={[styles.inputContainer, emailError && styles.inputError]}>
                <Ionicons
                  name="mail-outline"
                  size={20}
                  color={emailError ? "#EF4444" : "#6B7280"}
                  style={styles.inputIcon}
                />
                <TextInput
                  style={styles.input}
                  placeholder="Nhập email của bạn"
                  value={email}
                  onChangeText={(text) => {
                    setEmail(text);
                    setEmailError(false);
                    setErrorMessage("");
                  }}
                  keyboardType="email-address"
                  autoCapitalize="none"
                  autoComplete="email"
                />
              </View>
            </View>

            <View style={styles.inputGroup}>
              <Text style={styles.label}>Mật khẩu</Text>
              <View style={[styles.inputContainer, passwordError && styles.inputError]}>
                <Ionicons
                  name="lock-closed-outline"
                  size={20}
                  color={passwordError ? "#EF4444" : "#6B7280"}
                  style={styles.inputIcon}
                />
                <TextInput
                  style={styles.input}
                  placeholder="Nhập mật khẩu"
                  value={password}
                  onChangeText={(text) => {
                    setPassword(text);
                    setPasswordError(false);
                    setErrorMessage("");
                  }}
                  secureTextEntry={!showPassword}
                  autoCapitalize="none"
                />
                <TouchableOpacity
                  onPress={() => setShowPassword(!showPassword)}
                  style={styles.eyeIcon}
                >
                  <Ionicons
                    name={showPassword ? "eye-outline" : "eye-off-outline"}
                    size={20}
                    color="#6B7280"
                  />
                </TouchableOpacity>
              </View>
            </View>

            {errorMessage ? (
              <View style={styles.errorContainer}>
                <Ionicons name="alert-circle" size={20} color="#EF4444" />
                <Text style={styles.errorText}>{errorMessage}</Text>
              </View>
            ) : null}

            <TouchableOpacity
              style={styles.forgotPassword}
              onPress={() => router.push("/forgot-password")}
            >
              <Text style={styles.forgotPasswordText}>Quên mật khẩu?</Text>
            </TouchableOpacity>

            <TouchableOpacity
              style={[styles.loginButton, loading && styles.loginButtonDisabled]}
              onPress={handleLogin}
              disabled={loading}
            >
              {loading ? (
                <ActivityIndicator color="#FFFFFF" />
              ) : (
                <Text style={styles.loginButtonText}>Đăng Nhập</Text>
              )}
            </TouchableOpacity>

            <View style={styles.registerContainer}>
              <Text style={styles.registerText}>Chưa có tài khoản? </Text>
              <TouchableOpacity onPress={() => router.push("/register")}>
                <Text style={styles.registerLink}>Đăng ký ngay</Text>
              </TouchableOpacity>
            </View>
          </View>
        </View>
      </ScrollView>
    </KeyboardAvoidingView>
  );
}

const styles = StyleSheet.create({
  container: {
    flex: 1,
    backgroundColor: "#F9FAFB",
  },
  scrollContent: {
    flexGrow: 1,
    justifyContent: "center",
    padding: 24,
  },
  content: {
    width: "100%",
    maxWidth: 400,
    alignSelf: "center",
  },
  header: {
    marginBottom: 32,
    alignItems: "center",
  },
  logo: {
    width: 120,
    height: 120,
    marginBottom: 24,
  },
  title: {
    fontSize: 28,
    fontWeight: "700",
    color: "#1F2937",
    marginBottom: 8,
    textAlign: "center",
  },
  subtitle: {
    fontSize: 14,
    color: "#6B7280",
  },
  form: {
    backgroundColor: "#FFFFFF",
    borderRadius: 16,
    padding: 24,
    shadowColor: "#000",
    shadowOffset: { width: 0, height: 2 },
    shadowOpacity: 0.1,
    shadowRadius: 8,
    elevation: 3,
  },
  inputGroup: {
    marginBottom: 20,
  },
  label: {
    fontSize: 14,
    fontWeight: "600",
    color: "#1F2937",
    marginBottom: 8,
  },
  inputContainer: {
    flexDirection: "row",
    alignItems: "center",
    borderWidth: 1,
    borderColor: "#D1D5DB",
    borderRadius: 12,
    backgroundColor: "#F9FAFB",
  },
  inputIcon: {
    marginLeft: 12,
  },
  input: {
    flex: 1,
    padding: 14,
    fontSize: 16,
    color: "#1F2937",
  },
  eyeIcon: {
    padding: 12,
  },
  forgotPassword: {
    alignSelf: "flex-end",
    marginBottom: 24,
  },
  forgotPasswordText: {
    fontSize: 14,
    color: "#3B82F6",
    fontWeight: "500",
  },
  loginButton: {
    backgroundColor: "#3B82F6",
    padding: 16,
    borderRadius: 12,
    alignItems: "center",
    marginBottom: 24,
  },
  loginButtonDisabled: {
    opacity: 0.6,
  },
  loginButtonText: {
    color: "#FFFFFF",
    fontSize: 16,
    fontWeight: "600",
  },
  inputError: {
    borderColor: "#EF4444",
    borderWidth: 2,
  },
  errorContainer: {
    flexDirection: "row",
    alignItems: "center",
    backgroundColor: "#FEE2E2",
    padding: 12,
    borderRadius: 8,
    marginBottom: 16,
    gap: 8,
  },
  errorText: {
    flex: 1,
    color: "#DC2626",
    fontSize: 14,
    fontWeight: "500",
  },
  registerContainer: {
    flexDirection: "row",
    justifyContent: "center",
  },
  registerText: {
    color: "#6B7280",
    fontSize: 14,
  },
  registerLink: {
    color: "#3B82F6",
    fontSize: 14,
    fontWeight: "600",
  },
});
