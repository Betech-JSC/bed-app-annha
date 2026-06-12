import React, { useState, useEffect } from "react";
import {
  View,
  Text,
  ScrollView,
  StyleSheet,
  TouchableOpacity,
  ActivityIndicator,
  Alert,
  RefreshControl,
  Platform,
} from "react-native";
import { useRouter, useLocalSearchParams } from "expo-router";
import { roleApi } from "@/api/roleApi";
import { permissionApi } from "@/api/permissionApi";
import { Ionicons } from "@expo/vector-icons";
import { ScreenHeader } from "@/components";
import { getModuleLabel as getTranslatedModuleLabel, getPermissionDetail } from "@/utils/permissionTranslation";

interface Permission {
  id: number;
  name: string;
  description?: string;
}

interface Role {
  id: number;
  name: string;
  description?: string;
}

export default function RolePermissionsScreen() {
  const router = useRouter();
  const params = useLocalSearchParams();
  const roleId = params.id as string;

  const [role, setRole] = useState<Role | null>(null);
  const [allPermissions, setAllPermissions] = useState<Permission[]>([]);
  const [selectedPermissionIds, setSelectedPermissionIds] = useState<number[]>(
    []
  );
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [refreshing, setRefreshing] = useState(false);
  const [initialPermissionIds, setInitialPermissionIds] = useState<number[]>([]);
  const [hasChanges, setHasChanges] = useState(false);

  useEffect(() => {
    if (roleId) {
      loadData();
    }
  }, [roleId]);

  const loadData = async () => {
    try {
      setLoading(true);
      const [roleRes, permissionsRes] = await Promise.all([
        roleApi.getRole(parseInt(roleId)),
        permissionApi.getAllPermissions(),
      ]);

      if (roleRes.success) {
        setRole(roleRes.data);
        // Get permissions from role data
        const rolePermissions = roleRes.data.permissions || [];
        const permissionIds = rolePermissions.map((p: any) => typeof p === 'object' ? p.id : p);
        setSelectedPermissionIds(permissionIds);
        setInitialPermissionIds(permissionIds);
        setHasChanges(false);
      }

      if (permissionsRes.success) {
        setAllPermissions(permissionsRes.data || []);
      }
    } catch (error) {
      console.error("Error loading data:", error);
      Alert.alert("Lỗi", "Không thể tải dữ liệu");
    } finally {
      setLoading(false);
      setRefreshing(false);
    }
  };

  const onRefresh = () => {
    setRefreshing(true);
    loadData();
  };

  const togglePermission = (permissionId: number) => {
    setSelectedPermissionIds((prev) => {
      const newIds = prev.includes(permissionId)
        ? prev.filter((id) => id !== permissionId)
        : [...prev, permissionId];

      // Check if there are changes
      const sortedNew = [...newIds].sort((a, b) => a - b);
      const sortedInitial = [...initialPermissionIds].sort((a, b) => a - b);
      setHasChanges(JSON.stringify(sortedNew) !== JSON.stringify(sortedInitial));

      return newIds;
    });
  };

  const handleSelectAll = () => {
    const newIds = selectedPermissionIds.length === allPermissions.length
      ? []
      : allPermissions.map((p) => p.id);

    setSelectedPermissionIds(newIds);

    // Check if there are changes
    const sortedNew = [...newIds].sort((a, b) => a - b);
    const sortedInitial = [...initialPermissionIds].sort((a, b) => a - b);
    setHasChanges(JSON.stringify(sortedNew) !== JSON.stringify(sortedInitial));
  };

  const handleSave = async () => {
    if (!roleId) return;

    try {
      setSaving(true);
      const response = await roleApi.updateRole(
        parseInt(roleId),
        { permission_ids: selectedPermissionIds }
      );

      if (response.success) {
        setInitialPermissionIds(selectedPermissionIds);
        setHasChanges(false);
        Alert.alert("Thành công", "Đã cập nhật quyền cho vai trò");
        router.back();
      } else {
        Alert.alert("Lỗi", response.message || "Không thể cập nhật quyền");
      }
    } catch (error: any) {
      Alert.alert(
        "Lỗi",
        error.response?.data?.message || "Không thể cập nhật quyền"
      );
    } finally {
      setSaving(false);
    }
  };

  const groupPermissionsByModule = (permissions: Permission[]) => {
    const grouped: Record<string, Permission[]> = {};

    permissions.forEach((perm) => {
      const parts = perm.name.split(".");
      const module = parts[0] || "other";
      if (!grouped[module]) {
        grouped[module] = [];
      }
      grouped[module].push(perm);
    });

    return grouped;
  };

  const getModuleIcon = (module: string): any => {
    const icons: Record<string, string> = {
      project: "folder-open",
      progress: "trending-up",
      acceptance: "checkmark-done",
      cost: "wallet",
      additional_cost: "add-circle",
      revenue: "analytics",
      hr: "people",
      material: "cube",
      equipment: "construct",
      report: "document-text",
      invoice: "receipt",
      input_invoice: "download",
      contract: "document-attach",
      payment: "card",
      subcontractor: "business",
      subcontractor_payment: "cash",
      document: "file-tray-full",
      log: "calendar",
      defect: "warning",
      personnel: "people-circle",
      budgets: "calculator",
      receipts: "receipt-outline",
      suppliers: "storefront",
      change_request: "git-merge",
      issue: "bug",
      settings: "settings",
    };
    return icons[module] || "options";
  };

  const getModuleLabel = (module: string) => {
    return getTranslatedModuleLabel(module);
  };

  if (loading) {
    return (
      <View style={styles.centerContainer}>
        <ActivityIndicator size="large" color="#3B82F6" />
      </View>
    );
  }

  const groupedPermissions = groupPermissionsByModule(allPermissions);
  const allSelected = selectedPermissionIds.length === allPermissions.length;
  const someSelected =
    selectedPermissionIds.length > 0 &&
    selectedPermissionIds.length < allPermissions.length;

  return (
    <View style={styles.container}>
      <ScreenHeader
        title={role ? `Quản Lý Quyền - ${role.name}` : "Quản Lý Quyền"}
        showBackButton
      />

      <ScrollView
        style={styles.content}
        refreshControl={
          <RefreshControl refreshing={refreshing} onRefresh={onRefresh} />
        }
      >
        {/* Summary */}
        <View style={styles.summaryCard}>
          <View style={styles.summaryRow}>
            <Text style={styles.summaryLabel}>Tổng quyền:</Text>
            <Text style={styles.summaryValue}>
              {allPermissions.length} quyền
            </Text>
          </View>
          <View style={styles.summaryRow}>
            <Text style={styles.summaryLabel}>Đã chọn:</Text>
            <Text style={styles.summaryValue}>
              {selectedPermissionIds.length} quyền
            </Text>
          </View>
        </View>

        {/* Select All */}
        <TouchableOpacity
          style={styles.selectAllButton}
          onPress={handleSelectAll}
        >
          <View style={styles.selectAllContent}>
            <View
              style={[
                styles.checkbox,
                allSelected && styles.checkboxChecked,
                someSelected && styles.checkboxPartial,
              ]}
            >
              {allSelected && (
                <Ionicons name="checkmark" size={16} color="#FFFFFF" />
              )}
              {someSelected && !allSelected && (
                <View style={styles.partialIndicator} />
              )}
            </View>
            <Text style={styles.selectAllText}>
              {allSelected ? "Bỏ chọn tất cả" : "Chọn tất cả"}
            </Text>
          </View>
        </TouchableOpacity>

        {/* Permissions by Module */}
        {Object.entries(groupedPermissions).sort().map(([module, permissions]) => (
          <View key={module} style={styles.moduleSection}>
            <View style={styles.moduleHeader}>
              <View style={styles.moduleHeaderLeft}>
                <View style={styles.moduleIconBox}>
                  <Ionicons name={getModuleIcon(module)} size={18} color="#3B82F6" />
                </View>
                <Text style={styles.moduleTitle}>{getModuleLabel(module)}</Text>
              </View>
              <View style={styles.moduleBadge}>
                <Text style={styles.moduleBadgeText}>
                  {permissions.filter((p) =>
                    selectedPermissionIds.includes(p.id)
                  ).length}{" "}
                  / {permissions.length}
                </Text>
              </View>
            </View>

            <View style={styles.permissionsList}>
              {permissions.map((permission) => {
                const isSelected = selectedPermissionIds.includes(permission.id);
                const detail = getPermissionDetail(permission.name);
                return (
                  <TouchableOpacity
                    key={permission.id}
                    style={[
                      styles.permissionItem,
                      isSelected && styles.permissionItemSelected,
                    ]}
                    onPress={() => togglePermission(permission.id)}
                    activeOpacity={0.7}
                  >
                    <View style={styles.permissionContent}>
                      <View
                        style={[
                          styles.checkbox,
                          isSelected && styles.checkboxChecked,
                        ]}
                      >
                        {isSelected && (
                          <Ionicons name="checkmark" size={14} color="#FFFFFF" />
                        )}
                      </View>
                      <View style={styles.permissionInfo}>
                        <Text style={[
                          styles.permissionName,
                          isSelected && styles.permissionNameSelected
                        ]}>
                          {detail.label}
                        </Text>
                        <View style={styles.codeContainer}>
                          <Text style={styles.permissionCode}>
                            {permission.name}
                          </Text>
                        </View>
                        {(permission.description || detail.description) && (
                          <Text style={styles.permissionDescription}>
                            {permission.description || detail.description}
                          </Text>
                        )}
                      </View>
                    </View>
                  </TouchableOpacity>
                );
              })}
            </View>
          </View>
        ))}
      </ScrollView>

      {/* Save Button - Floating Action Button */}
      {hasChanges && (
        <View style={styles.floatingSaveContainer}>
          <TouchableOpacity
            style={[styles.floatingSaveButton, saving && styles.saveButtonDisabled]}
            onPress={handleSave}
            disabled={saving}
          >
            {saving ? (
              <ActivityIndicator size="small" color="#FFFFFF" />
            ) : (
              <>
                <Ionicons name="checkmark-circle" size={24} color="#FFFFFF" />
                <Text style={styles.floatingSaveButtonText}>Lưu Thay Đổi</Text>
              </>
            )}
          </TouchableOpacity>
        </View>
      )}

      {/* Fixed Save Button at Bottom */}
      <View style={styles.footer}>
        <TouchableOpacity
          style={[
            styles.saveButton,
            saving && styles.saveButtonDisabled,
            hasChanges && styles.saveButtonActive,
          ]}
          onPress={handleSave}
          disabled={saving || !hasChanges}
        >
          {saving ? (
            <ActivityIndicator size="small" color="#FFFFFF" />
          ) : (
            <>
              <Ionicons name="save" size={20} color="#FFFFFF" />
              <Text style={styles.saveButtonText}>
                {hasChanges ? "Lưu Thay Đổi" : "Lưu Quyền"}
              </Text>
            </>
          )}
        </TouchableOpacity>
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  container: {
    flex: 1,
    backgroundColor: "#F3F4F6",
  },
  centerContainer: {
    flex: 1,
    justifyContent: "center",
    alignItems: "center",
    backgroundColor: "#F3F4F6",
  },
  content: {
    flex: 1,
    padding: 16,
  },
  summaryCard: {
    backgroundColor: "#3B82F6",
    borderRadius: 16,
    padding: 20,
    marginBottom: 16,
    shadowColor: "#3B82F6",
    shadowOffset: { width: 0, height: 4 },
    shadowOpacity: 0.2,
    shadowRadius: 8,
    elevation: 4,
  },
  summaryRow: {
    flexDirection: "row",
    justifyContent: "space-between",
    alignItems: "center",
    marginBottom: 6,
  },
  summaryLabel: {
    fontSize: 14,
    color: "rgba(255, 255, 255, 0.8)",
    fontWeight: "600",
  },
  summaryValue: {
    fontSize: 18,
    fontWeight: "800",
    color: "#FFFFFF",
  },
  selectAllButton: {
    backgroundColor: "#FFFFFF",
    borderRadius: 12,
    padding: 16,
    marginBottom: 24,
    shadowColor: "#000",
    shadowOffset: { width: 0, height: 2 },
    shadowOpacity: 0.05,
    shadowRadius: 4,
    elevation: 2,
  },
  selectAllContent: {
    flexDirection: "row",
    alignItems: "center",
    gap: 12,
  },
  selectAllText: {
    fontSize: 16,
    fontWeight: "700",
    color: "#1F2937",
  },
  moduleSection: {
    marginBottom: 28,
  },
  moduleHeader: {
    flexDirection: "row",
    justifyContent: "space-between",
    alignItems: "center",
    marginBottom: 14,
    paddingHorizontal: 4,
  },
  moduleHeaderLeft: {
    flexDirection: "row",
    alignItems: "center",
    gap: 10,
  },
  moduleIconBox: {
    width: 32,
    height: 32,
    borderRadius: 8,
    backgroundColor: "#EFF6FF",
    justifyContent: "center",
    alignItems: "center",
  },
  moduleTitle: {
    fontSize: 18,
    fontWeight: "800",
    color: "#1F2937",
    letterSpacing: -0.5,
  },
  moduleBadge: {
    backgroundColor: "#E5E7EB",
    paddingHorizontal: 10,
    paddingVertical: 4,
    borderRadius: 12,
  },
  moduleBadgeText: {
    fontSize: 12,
    fontWeight: "700",
    color: "#4B5563",
  },
  permissionsList: {
    backgroundColor: "#FFFFFF",
    borderRadius: 16,
    padding: 8,
    shadowColor: "#000",
    shadowOffset: { width: 0, height: 2 },
    shadowOpacity: 0.05,
    shadowRadius: 4,
    elevation: 2,
  },
  permissionItem: {
    borderRadius: 10,
    padding: 12,
    marginBottom: 4,
    borderWidth: 1,
    borderColor: "transparent",
  },
  permissionItemSelected: {
    backgroundColor: "#F0F9FF",
    borderColor: "#BAE6FD",
  },
  permissionContent: {
    flexDirection: "row",
    alignItems: "flex-start",
    gap: 12,
  },
  checkbox: {
    width: 22,
    height: 22,
    borderRadius: 6,
    borderWidth: 2,
    borderColor: "#D1D5DB",
    justifyContent: "center",
    alignItems: "center",
    marginTop: 2,
  },
  checkboxChecked: {
    backgroundColor: "#3B82F6",
    borderColor: "#3B82F6",
  },
  checkboxPartial: {
    backgroundColor: "#3B82F6",
    borderColor: "#3B82F6",
  },
  partialIndicator: {
    width: 10,
    height: 2,
    backgroundColor: "#FFFFFF",
    borderRadius: 1,
  },
  permissionInfo: {
    flex: 1,
  },
  permissionName: {
    fontSize: 15,
    fontWeight: "600",
    color: "#374151",
    marginBottom: 4,
  },
  permissionNameSelected: {
    color: "#0369A1",
    fontWeight: "700",
  },
  codeContainer: {
    backgroundColor: "#F9FAFB",
    alignSelf: "flex-start",
    paddingHorizontal: 6,
    paddingVertical: 2,
    borderRadius: 4,
    marginBottom: 6,
    borderWidth: 1,
    borderColor: "#F3F4F6",
  },
  permissionCode: {
    fontSize: 11,
    color: "#9CA3AF",
    fontFamily: Platform.OS === "ios" ? "Courier" : "monospace",
  },
  permissionDescription: {
    fontSize: 13,
    color: "#6B7280",
    lineHeight: 18,
  },
  footer: {
    padding: 16,
    paddingBottom: Platform.OS === 'ios' ? 34 : 16,
    backgroundColor: "#FFFFFF",
    borderTopWidth: 1,
    borderTopColor: "#E5E7EB",
  },
  saveButton: {
    backgroundColor: "#E5E7EB",
    borderRadius: 14,
    padding: 16,
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "center",
    gap: 10,
  },
  saveButtonActive: {
    backgroundColor: "#1F2937",
    shadowColor: "#000",
    shadowOffset: { width: 0, height: 4 },
    shadowOpacity: 0.2,
    shadowRadius: 6,
    elevation: 4,
  },
  saveButtonDisabled: {
    opacity: 0.6,
  },
  saveButtonText: {
    color: "#FFFFFF",
    fontSize: 16,
    fontWeight: "700",
  },
  floatingSaveContainer: {
    position: "absolute",
    bottom: 100,
    left: 20,
    right: 20,
    zIndex: 1000,
  },
  floatingSaveButton: {
    backgroundColor: "#10B981",
    borderRadius: 16,
    padding: 18,
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "center",
    gap: 10,
    shadowColor: "#10B981",
    shadowOffset: { width: 0, height: 6 },
    shadowOpacity: 0.3,
    shadowRadius: 10,
    elevation: 8,
  },
  floatingSaveButtonText: {
    color: "#FFFFFF",
    fontSize: 16,
    fontWeight: "800",
  },
});
