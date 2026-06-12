import React, { useState, useEffect } from "react";
import {
  View,
  Text,
  StyleSheet,
  TouchableOpacity,
  ActivityIndicator,
  Alert,
} from "react-native";
import { useRouter, useLocalSearchParams, useFocusEffect } from "expo-router";
import { useSelector } from "react-redux";
import type { RootState } from "@/reducers/index";
import { newAcceptanceApi, Acceptance } from "@/api/acceptanceApi";
import { projectApi, Project } from "@/api/projectApi";
import { personnelApi } from "@/api/personnelApi";
import { Ionicons } from "@expo/vector-icons";
import { AcceptanceChecklist, ScreenHeader, PermissionDenied } from "@/components";
import { useProjectPermissions } from "@/hooks/usePermissions";
import { Permissions } from "@/constants/Permissions";

export default function AcceptanceScreen() {
  const router = useRouter();
  const { id } = useLocalSearchParams<{ id: string }>();
  const user = useSelector((state: RootState) => state.user);
  const [stages, setStages] = useState<Acceptance[]>([]);
  const [project, setProject] = useState<Project | null>(null);
  const [loading, setLoading] = useState(true);
  const [isSupervisor, setIsSupervisor] = useState(false);
  const [permissionDenied, setPermissionDenied] = useState(false);
  const [permissionMessage, setPermissionMessage] = useState("");

  useEffect(() => {
    loadProject();
    loadStages();
    loadPersonnel();
  }, [id]);

  // Reload data when screen comes into focus
  useFocusEffect(
    React.useCallback(() => {
      if (id) {
        loadStages();
      }
    }, [id])
  );

  const loadProject = async () => {
    try {
      const response = await projectApi.getProject(id!);
      if (response.success) {
        setProject(response.data);
      }
    } catch (error) {
      console.error("Error loading project:", error);
    }
  };

  const loadStages = async () => {
    try {
      setLoading(true);
      setPermissionDenied(false);
      const response = await newAcceptanceApi.getAll(id!);
      if (response.success) {
        setStages(response.data || []);
      }
    } catch (error: any) {
      if (error.response?.status === 403) {
        setPermissionDenied(true);
        setPermissionMessage(error.response?.data?.message || "Bạn không có quyền xem thông tin nghiệm thu của dự án này.");
      } else {
        console.error("Error loading stages:", error);
      }
    } finally {
      setLoading(false);
    }
  };

  // Background refresh: không set loading nên AcceptanceChecklist không unmount,
  // tránh race condition khi refresh sau các thao tác duyệt/hoàn duyệt.
  const silentRefresh = async () => {
    try {
      const response = await newAcceptanceApi.getAll(id!);
      if (response.success) {
        setStages(response.data || []);
      }
    } catch (error) {
      console.error("Error refreshing stages:", error);
    }
  };

  const loadPersonnel = async () => {
    if (!id || !user?.id) return;
    try {
      const response = await personnelApi.getPersonnel(id);
      if (response.success) {
        const personnel = response.data || [];
        const supervisor = personnel.find(
          (p: any) =>
            p.user_id?.toString() === user.id?.toString() &&
            (p.role === "supervisor" || p.role === "supervisor_guest")
        );
        setIsSupervisor(!!supervisor);
      }
    } catch (error) {
      console.error("Error loading personnel:", error);
    }
  };

  // Xác định role của user (for display purposes only, not for authorization)
  const isProjectManager = project?.project_manager_id?.toString() === user?.id?.toString();
  const isCustomer = project?.customer_id?.toString() === user?.id?.toString();
  // Use project-specific permission checks
  const { hasPermission, loading: loadingPermissions } = useProjectPermissions(id);
  const isAdmin = hasPermission("*");
  const canView = hasPermission(Permissions.ACCEPTANCE_VIEW);
  const canCreate = hasPermission(Permissions.ACCEPTANCE_CREATE);
  const canUpdate = hasPermission(Permissions.ACCEPTANCE_UPDATE);
  const canApproveLevel1 = hasPermission(Permissions.ACCEPTANCE_APPROVE_LEVEL_1);
  const canApproveLevel2 = hasPermission(Permissions.ACCEPTANCE_APPROVE_LEVEL_2);
  const canApproveLevel3 = hasPermission(Permissions.ACCEPTANCE_APPROVE_LEVEL_3);

  if (loading || loadingPermissions) {
    return (
      <View style={styles.container}>
        <ScreenHeader title="Nghiệm Thu" showBackButton />
        <View style={styles.centerContainer}>
          <ActivityIndicator size="large" color="#3B82F6" />
        </View>
      </View>
    );
  }

  if (!canView || permissionDenied) {
    return (
      <View style={styles.container}>
        <ScreenHeader title="Nghiệm Thu" showBackButton />
        <PermissionDenied message={permissionMessage || "Bạn không có quyền xem thông tin nghiệm thu của dự án này."} />
      </View>
    );
  }

  return (
    <View style={styles.container}>
      <ScreenHeader title="Nghiệm Thu" showBackButton />

      <AcceptanceChecklist
        stages={stages}
        projectId={id}
        isProjectManager={isProjectManager}
        isCustomer={isCustomer}
        isSupervisor={isSupervisor}
        isAdmin={isAdmin}
        canApproveLevel1={canApproveLevel1}
        canApproveLevel2={canApproveLevel2}
        canApproveLevel3={canApproveLevel3}
        canCreate={canCreate}
        canUpdate={canUpdate}
        canDelete={hasPermission(Permissions.ACCEPTANCE_DELETE)}
        canRevert={hasPermission(Permissions.ACCEPTANCE_REVERT)}
        canCreateDefect={hasPermission(Permissions.DEFECT_CREATE)}
        onRefresh={silentRefresh}
        onNavigateToDefects={(stageId?: number) => {
          if (stageId) {
            router.push(`/projects/${id}/defects?acceptance_stage_id=${stageId}`);
          } else {
            router.push(`/projects/${id}/defects`);
          }
        }}
      />
    </View>
  );
}

const styles = StyleSheet.create({
  container: {
    flex: 1,
    backgroundColor: "#F9FAFB",
  },
  centerContainer: {
    flex: 1,
    justifyContent: "center",
    alignItems: "center",
    backgroundColor: "#F9FAFB",
  },
});
