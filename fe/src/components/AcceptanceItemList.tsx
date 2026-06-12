import React, { useState, useEffect } from "react";
import {
  View,
  Text,
  StyleSheet,
  TouchableOpacity,
  Alert,
  ScrollView,
  Image,
  Modal,
  ActivityIndicator,
  TextInput,
  KeyboardAvoidingView,
  Platform,
} from "react-native";
import { useSelector } from "react-redux";
import type { RootState } from "@/reducers/index";
import { Ionicons } from "@expo/vector-icons";
import { Acceptance, acceptanceApi } from "@/api/acceptanceApi";

// DEPRECATED: This component is legacy dead code. 
// Use AcceptanceChecklist.tsx instead (uses new flat Acceptance model).
// These type aliases exist only to prevent TS build errors:
type AcceptanceItem = Acceptance & { acceptance_status?: string; can_accept?: boolean; start_date?: string; end_date?: string; template?: any; acceptance_template_id?: number; };
type AcceptanceStage = { id: number; completion_percentage?: number; [key: string]: any };
import AcceptanceItemForm from "./AcceptanceItemForm";
import { PermissionGuard } from "./PermissionGuard";
import { Permissions } from "@/constants/Permissions";
import { UniversalFileUploader } from "@/components";
import { defectApi } from "@/api/defectApi";
import { attachmentApi } from "@/api/attachmentApi";
import { ganttApi } from "@/api/ganttApi";
import { isAdmin } from "@/utils/permissions";

interface AcceptanceItemListProps {
  stage: AcceptanceStage;
  projectId: string | number;
  items: AcceptanceItem[];
  onRefresh: () => void;
  onItemApprove: (itemId: number) => Promise<void>;
  onItemReject: (itemId: number, reason: string) => Promise<void>;
  isProjectManager?: boolean;
  isCustomer?: boolean;
  isSupervisor?: boolean;
}

export default function AcceptanceItemList({
  stage,
  projectId,
  items,
  onRefresh,
  onItemApprove,
  onItemReject,
  isProjectManager = false,
  isCustomer = false,
  isSupervisor = false,
}: AcceptanceItemListProps) {
  const [showForm, setShowForm] = useState(false);
  const [selectedItem, setSelectedItem] = useState<AcceptanceItem | null>(null);
  const [expanded, setExpanded] = useState(true);
  const [uploadModalVisible, setUploadModalVisible] = useState(false);
  const [uploadingItemId, setUploadingItemId] = useState<number | null>(null);
  const [uploading, setUploading] = useState(false);
  const [deletingAttachmentId, setDeletingAttachmentId] = useState<number | null>(null);
  const [previewImage, setPreviewImage] = useState<string | null>(null);
  const [uploadNotes, setUploadNotes] = useState("");
  const [itemDefects, setItemDefects] = useState<Record<number, number>>({});
  const [itemTaskProgress, setItemTaskProgress] = useState<Record<number, number>>({});
  const user = useSelector((state: RootState) => state.user);
  const { permissions } = useSelector((state: RootState) => state.permissions);

  // Kiểm tra nếu user là admin từ permissions
  const isAdminUser = isAdmin(permissions);

  // Kiểm tra quyền upload files cho item
  const canUploadFiles = (item: AcceptanceItem): boolean => {
    if (!user?.id) return false;

    // Admin luôn có quyền upload
    if (isAdminUser) return true;

    // Project manager có quyền upload
    if (isProjectManager) return true;

    // Người tạo có quyền upload khi ở trạng thái draft hoặc submitted
    if (item.created_by?.toString() === user.id.toString()) {
      return item.workflow_status === "draft" || item.workflow_status === "submitted";
    }

    return false;
  };

  const getStatusColor = (status: string): string => {
    switch (status) {
      case "approved":
        return "#10B981";
      case "rejected":
        return "#EF4444";
      case "pending":
        return "#F59E0B";
      default:
        return "#6B7280";
    }
  };

  const getStatusLabel = (status: string): string => {
    switch (status) {
      case "approved":
        return "Đạt";
      case "rejected":
        return "Không đạt";
      case "pending":
        return "Chưa nghiệm thu";
      case "not_started":
        return "Chưa bắt đầu";
      default:
        return status;
    }
  };

  const getWorkflowStatusLabel = (status: string): string => {
    switch (status) {
      case "draft":
        return "Nháp";
      case "submitted":
        return "Đã gửi duyệt";
      case "supervisor_approved":
        return "Giám sát đã duyệt";
      case "project_manager_approved":
        return "QLDA đã duyệt";
      case "customer_approved":
        return "KH đã duyệt";
      case "rejected":
        return "Đã từ chối";
      default:
        return status;
    }
  };

  const getWorkflowStatusColor = (status: string): string => {
    switch (status) {
      case "draft":
        return "#6B7280";
      case "submitted":
        return "#3B82F6";
      case "supervisor_approved":
        return "#10B981";
      case "project_manager_approved":
        return "#10B981";
      case "customer_approved":
        return "#10B981";
      case "rejected":
        return "#EF4444";
      default:
        return "#6B7280";
    }
  };

  const handleCreateItem = async (data: any) => {
    try {
      await acceptanceApi.createItem(projectId, stage.id, data);
      Alert.alert("Thành công", "Đã tạo hạng mục");
      onRefresh();
    } catch (error: any) {
      throw error;
    }
  };

  const handleUpdateItem = async (data: any) => {
    if (!selectedItem) return;
    try {
      await acceptanceApi.updateItem(projectId, stage.id, selectedItem.id, data);
      Alert.alert("Thành công", "Đã cập nhật hạng mục");
      onRefresh();
    } catch (error: any) {
      throw error;
    }
  };

  const handleDeleteItem = async (itemId: number) => {
    Alert.alert(
      "Xác nhận xóa",
      "Bạn có chắc chắn muốn xóa hạng mục này?",
      [
        { text: "Hủy", style: "cancel" },
        {
          text: "Xóa",
          style: "destructive",
          onPress: async () => {
            try {
              await acceptanceApi.deleteItem(projectId, stage.id, itemId);
              Alert.alert("Thành công", "Đã xóa hạng mục");
              onRefresh();
            } catch (error: any) {
              Alert.alert("Lỗi", error.response?.data?.message || "Không thể xóa hạng mục");
            }
          },
        },
      ]
    );
  };

  const handleApprove = async (item: AcceptanceItem) => {
    if (!item.can_accept) {
      Alert.alert("Lỗi", "Hạng mục chỉ được nghiệm thu sau khi hoàn thành (ngày kết thúc đã qua)");
      return;
    }

    Alert.prompt(
      "Nghiệm thu hạng mục",
      "Nhập ghi chú (tùy chọn):",
      [
        { text: "Hủy", style: "cancel" },
        {
          text: "Đạt",
          onPress: async (notes) => {
            try {
              await acceptanceApi.approveItem(projectId, stage.id, item.id, notes);
              Alert.alert("Thành công", "Hạng mục đã được nghiệm thu (Đạt)");
              onRefresh();
            } catch (error: any) {
              Alert.alert("Lỗi", error.response?.data?.message || "Không thể nghiệm thu");
            }
          },
        },
      ],
      "plain-text"
    );
  };

  const handleSubmit = async (item: AcceptanceItem) => {
    try {
      await acceptanceApi.submitItem(projectId, stage.id, item.id);
      Alert.alert("Thành công", "Đã gửi duyệt hạng mục nghiệm thu thành công");
      onRefresh();
    } catch (error: any) {
      Alert.alert("Lỗi", error.response?.data?.message || "Không thể gửi duyệt");
    }
  };

  const handleSupervisorApprove = async (item: AcceptanceItem) => {
    try {
      await acceptanceApi.supervisorApproveItem(projectId, stage.id, item.id);
      Alert.alert("Thành công", "Đã duyệt thành công");
      // Delay nhỏ để backend xử lý xong trước khi refresh
      setTimeout(() => {
        onRefresh();
      }, 500);
    } catch (error: any) {
      Alert.alert("Lỗi", error.response?.data?.message || "Không thể duyệt");
    }
  };

  const handleProjectManagerApprove = async (item: AcceptanceItem) => {
    try {
      await acceptanceApi.projectManagerApproveItem(projectId, stage.id, item.id);
      Alert.alert("Thành công", "Đã duyệt thành công");
      // Delay nhỏ để backend xử lý xong trước khi refresh
      setTimeout(() => {
        onRefresh();
      }, 500);
    } catch (error: any) {
      Alert.alert("Lỗi", error.response?.data?.message || "Không thể duyệt");
    }
  };

  const handleCustomerApprove = async (item: AcceptanceItem) => {
    try {
      await acceptanceApi.customerApproveItem(projectId, stage.id, item.id);
      Alert.alert("Thành công", "Đã duyệt nghiệm thu thành công");
      // Delay nhỏ để backend xử lý xong (tạo ConstructionLog, cập nhật progress) trước khi refresh
      setTimeout(() => {
        onRefresh();
      }, 1000);
    } catch (error: any) {
      Alert.alert("Lỗi", error.response?.data?.message || "Không thể duyệt");
    }
  };

  const handleOpenUploadModal = (itemId: number) => {
    setUploadingItemId(itemId);
    const item = items.find(i => i.id === itemId);
    setUploadNotes(item?.notes || "");
    setUploadModalVisible(true);
  };

  const handleUploadComplete = async (files: any[]) => {
    if (!uploadingItemId || !projectId || files.length === 0) return;

    try {
      setUploading(true);
      const attachmentIds = files
        .map((f) => f.attachment_id || f.id)
        .filter((id) => id);

      if (attachmentIds.length > 0) {
        await acceptanceApi.attachFilesToItem(projectId, stage.id, uploadingItemId, attachmentIds);

        // Cập nhật ghi chú nếu có
        if (uploadNotes.trim()) {
          const item = items.find(i => i.id === uploadingItemId);
          if (item) {
            try {
              await acceptanceApi.updateItem(
                projectId,
                stage.id,
                uploadingItemId,
                { notes: uploadNotes.trim() }
              );
            } catch (error) {
              console.error("Error updating notes:", error);
            }
          }
        }

        Alert.alert("Thành công", "Đã upload hình ảnh nghiệm thu thực tế");
        setUploadModalVisible(false);
        setUploadingItemId(null);
        setUploadNotes("");
        onRefresh();
      }
    } catch (error: any) {
      Alert.alert("Lỗi", error.response?.data?.message || "Không thể đính kèm file");
    } finally {
      setUploading(false);
    }
  };

  const handleDeleteAttachment = async (itemId: number, attachmentId: number, attachmentName?: string) => {
    Alert.alert(
      "Xác nhận xóa",
      `Bạn có chắc chắn muốn xóa ${attachmentName ? `file "${attachmentName}"` : "file này"}?`,
      [
        { text: "Hủy", style: "cancel" },
        {
          text: "Xóa",
          style: "destructive",
          onPress: async () => {
            try {
              setDeletingAttachmentId(attachmentId);
              await attachmentApi.deleteAttachment(attachmentId);
              Alert.alert("Thành công", "Đã xóa file thành công");
              onRefresh();
            } catch (error: any) {
              Alert.alert("Lỗi", error.response?.data?.message || "Không thể xóa file");
            } finally {
              setDeletingAttachmentId(null);
            }
          },
        },
      ]
    );
  };

  // Kiểm tra quyền xóa file
  const canDeleteAttachment = (attachment: any): boolean => {
    if (!user?.id) return false;

    // Admin luôn có quyền xóa
    if (isAdminUser) return true;

    // Project manager có quyền xóa
    if (isProjectManager) return true;

    // Người upload file có quyền xóa file của mình
    if (attachment.uploaded_by?.toString() === user.id.toString()) {
      return true;
    }

    return false;
  };

  useEffect(() => {
    // Load defects and task progress for items with task_id
    const loadDefectsAndProgress = async () => {
      const defectsMap: Record<number, number> = {};
      const progressMap: Record<number, number> = {};

      // Load all defects once
      try {
        const defectsResponse = await defectApi.getDefects(projectId);
        if (defectsResponse.success) {
          const allDefects = defectsResponse.data || [];
          items.forEach((item) => {
            if (item.task_id) {
              const openDefects = allDefects.filter(
                (defect: any) =>
                  defect.task_id === item.task_id &&
                  (defect.status === 'open' || defect.status === 'in_progress')
              );
              defectsMap[item.id] = openDefects.length;
            }
          });
        }
      } catch (error) {
        console.error("Error loading defects:", error);
      }

      // Load task progress for items with task_id
      // Always reload from API to get latest progress after acceptance updates
      for (const item of items) {
        if (item.task_id) {
          try {
            // Always reload from API to ensure we have the latest progress
            // This is important after acceptance approval which updates task progress
            const taskResponse = await ganttApi.getTask(projectId.toString(), item.task_id.toString());
            if (taskResponse.success && taskResponse.data) {
              const task = taskResponse.data;
              if (task.progress_percentage !== undefined) {
                progressMap[item.id] = task.progress_percentage;
              }
            } else if (item.task && item.task.progress_percentage !== undefined) {
              // Fallback to item.task if API call fails
              progressMap[item.id] = item.task.progress_percentage;
            }
          } catch (taskError) {
            console.error(`Error loading task ${item.task_id} progress:`, taskError);
            // Fallback to item.task if available
            if (item.task && item.task.progress_percentage !== undefined) {
              progressMap[item.id] = item.task.progress_percentage;
            }
          }
        }
      }

      setItemDefects(defectsMap);
      setItemTaskProgress(progressMap);
    };

    if (items.length > 0) {
      loadDefectsAndProgress();
    }
  }, [items, projectId]);

  const handleWorkflowReject = async (item: AcceptanceItem) => {
    Alert.prompt(
      "Từ chối nghiệm thu",
      "Nhập lý do từ chối:",
      [
        { text: "Hủy", style: "cancel" },
        {
          text: "Từ chối",
          onPress: async (reason) => {
            if (!reason || !reason.trim()) {
              Alert.alert("Lỗi", "Vui lòng nhập lý do từ chối");
              return;
            }
            try {
              await acceptanceApi.workflowRejectItem(projectId, stage.id, item.id, reason);
              Alert.alert("Thành công", "Đã từ chối nghiệm thu");
              onRefresh();
            } catch (error: any) {
              Alert.alert("Lỗi", error.response?.data?.message || "Không thể từ chối");
            }
          },
        },
      ],
      "plain-text"
    );
  };

  const handleReject = async (item: AcceptanceItem) => {
    if (!item.can_accept) {
      Alert.alert("Lỗi", "Hạng mục chỉ được nghiệm thu sau khi hoàn thành (ngày kết thúc đã qua)");
      return;
    }

    Alert.prompt(
      "Từ chối nghiệm thu",
      "Nhập lý do từ chối:",
      [
        { text: "Hủy", style: "cancel" },
        {
          text: "Không đạt",
          onPress: async (reason) => {
            if (!reason || !reason.trim()) {
              Alert.alert("Lỗi", "Vui lòng nhập lý do từ chối");
              return;
            }
            try {
              await acceptanceApi.rejectItem(projectId, stage.id, item.id, reason);
              Alert.alert("Thành công", "Hạng mục đã bị từ chối nghiệm thu (Không đạt)");
              onRefresh();
            } catch (error: any) {
              Alert.alert("Lỗi", error.response?.data?.message || "Không thể từ chối nghiệm thu");
            }
          },
        },
      ],
      "plain-text"
    );
  };

  const handleRevertToDraft = (item: AcceptanceItem) => {
    Alert.alert(
      "Xác nhận hoàn duyệt",
      "Hạng mục này sẽ được đưa về trạng thái Nháp để có thể chỉnh sửa hoặc xóa. Bạn có chắc chắn?",
      [
        { text: "Hủy", style: "cancel" },
        {
          text: "Đồng ý",
          onPress: async () => {
            try {
              await acceptanceApi.revertItemToDraft(projectId, stage.id, item.id);
              Alert.alert("Thành công", "Hạng mục đã được hoàn về trạng thái nháp.");
              onRefresh();
            } catch (error: any) {
              Alert.alert("Lỗi", error.response?.data?.message || "Không thể hoàn duyệt");
            }
          },
        },
      ]
    );
  };

  return (
    <View style={styles.container}>
      <TouchableOpacity
        style={styles.header}
        onPress={() => setExpanded(!expanded)}
      >
        <View style={styles.headerLeft}>
          <Ionicons
            name={expanded ? "chevron-down" : "chevron-forward"}
            size={20}
            color="#6B7280"
          />
          <Text style={styles.headerTitle}>Hạng mục ({items.length})</Text>
          <View
            style={[
              styles.completionBadge,
              {
                backgroundColor:
                  stage.completion_percentage === 100
                    ? "#10B98120"
                    : stage.completion_percentage > 0
                      ? "#F59E0B20"
                      : "#6B728020",
              },
            ]}
          >
            <Text
              style={[
                styles.completionText,
                {
                  color:
                    stage.completion_percentage === 100
                      ? "#10B981"
                      : stage.completion_percentage > 0
                        ? "#F59E0B"
                        : "#6B7280",
                },
              ]}
            >
              {stage.completion_percentage?.toFixed(0) || 0}%
            </Text>
          </View>
        </View>
        {/* Add Button removed as requested */}
      </TouchableOpacity>

      {expanded && (
        <View style={styles.itemsContainer}>
          {items.length === 0 ? (
            <View style={styles.emptyContainer}>
              <Ionicons name="document-text-outline" size={48} color="#D1D5DB" />
              <Text style={styles.emptyText}>Chưa có hạng mục nghiệm thu</Text>
            </View>
          ) : (
            items.map((item) => (
              <View key={item.id} style={styles.itemCard}>
                <TouchableOpacity
                  style={styles.itemHeader}
                  onPress={() => {
                    setSelectedItem(item);
                    setShowForm(true);
                  }}
                  activeOpacity={0.7}
                >
                  <View style={styles.itemHeaderLeft}>
                    <View
                      style={[
                        styles.statusIndicator,
                        { backgroundColor: getStatusColor(item.acceptance_status) + "20" },
                      ]}
                    >
                      <View
                        style={[
                          styles.statusDot,
                          { backgroundColor: getStatusColor(item.acceptance_status) },
                        ]}
                      />
                    </View>
                    <View style={styles.itemInfo}>
                      <Text style={styles.itemName}>{item.name}</Text>
                      <View style={styles.itemMeta}>
                        <View style={styles.dateInfo}>
                          <Ionicons name="calendar-outline" size={12} color="#6B7280" />
                          <Text style={styles.itemDates}>
                            {new Date(item.start_date).toLocaleDateString("vi-VN", { day: '2-digit', month: '2-digit' })} -{" "}
                            {new Date(item.end_date).toLocaleDateString("vi-VN", { day: '2-digit', month: '2-digit' })}
                          </Text>
                        </View>
                      </View>
                    </View>
                  </View>
                  <View style={styles.itemHeaderRight}>
                    <View
                      style={[
                        styles.statusBadge,
                        { backgroundColor: getStatusColor(item.acceptance_status) + "20" },
                      ]}
                    >
                      <Text
                        style={[
                          styles.statusText,
                          { color: getStatusColor(item.acceptance_status) },
                        ]}
                      >
                        {getStatusLabel(item.acceptance_status)}
                      </Text>
                    </View>
                    <Ionicons name="chevron-forward" size={16} color="#9CA3AF" />
                  </View>
                </TouchableOpacity>

                {/* Description - Thông tin cơ bản */}
                {item.description && (
                  <View style={styles.descriptionContainer}>
                    <Text style={styles.itemDescription}>{item.description}</Text>
                  </View>
                )}

                {/* Task và Template info - Liên kết với công việc */}
                {(item.task || item.template) && (
                  <View style={styles.infoRow}>
                    {item.task && (
                      <View style={styles.taskProgressContainer}>
                        <View style={styles.infoItem}>
                          <Ionicons name="construct-outline" size={14} color="#6B7280" />
                          <Text style={styles.infoText}>{item.task.name}</Text>
                        </View>
                        {(() => {
                          const taskProgress = item.task?.progress_percentage ?? itemTaskProgress[item.id] ?? 0;
                          const progressValue = typeof taskProgress === 'number' ? taskProgress : 0;
                          return (
                            <View style={styles.taskProgressInfo}>
                              <View style={styles.taskProgressBarContainer}>
                                <View style={[styles.taskProgressBar, { width: `${Math.min(100, Math.max(0, progressValue))}%` }]} />
                              </View>
                              <Text style={styles.taskProgressText}>
                                {progressValue.toFixed(0)}%
                              </Text>
                            </View>
                          );
                        })()}
                      </View>
                    )}
                    {item.template && (
                      <View style={styles.infoItem}>
                        <Ionicons name="document-text-outline" size={14} color="#6B7280" />
                        <Text style={styles.infoText}>{item.template.name}</Text>
                      </View>
                    )}
                  </View>
                )}

                {/* Standard - Tiêu chuẩn nghiệm thu */}
                {item.template?.standard && (
                  <View style={styles.standardContainer}>
                    <Text style={styles.standardLabel}>Tiêu chuẩn cho phép:</Text>
                    <Text style={styles.standardText}>{item.template.standard}</Text>
                  </View>
                )}

                {/* Attachments Section - Hình ảnh nghiệm thu thực tế */}
                <View style={styles.attachmentsSection}>
                  <View style={styles.attachmentsHeader}>
                    <View style={styles.attachmentsHeaderLeft}>
                      <View style={[
                        styles.attachmentsIconContainer,
                        (item.attachments?.length || 0) > 0 && styles.attachmentsIconContainerCompleted
                      ]}>
                        <Ionicons
                          name={(item.attachments?.length || 0) > 0 ? "checkmark-circle" : "images-outline"}
                          size={18}
                          color={(item.attachments?.length || 0) > 0 ? "#10B981" : "#3B82F6"}
                        />
                      </View>
                      <View style={styles.attachmentsTitleContainer}>
                        <Text style={styles.attachmentsTitle}>
                          Hình ảnh nghiệm thu thực tế
                        </Text>
                        <Text style={styles.attachmentsSubtitle}>
                          {item.attachments && item.attachments.length > 0
                            ? `${item.attachments.length} ảnh đã upload`
                            : "Chưa có hình ảnh - Vui lòng upload để tiếp tục"}
                        </Text>
                      </View>
                    </View>
                    {canUploadFiles(item) && (
                      <TouchableOpacity
                        style={[
                          styles.uploadButtonInline,
                          (item.attachments?.length || 0) === 0 && styles.uploadButtonInlinePrimary
                        ]}
                        onPress={() => handleOpenUploadModal(item.id)}
                      >
                        <Ionicons
                          name={item.attachments && item.attachments.length > 0 ? "add-circle-outline" : "cloud-upload-outline"}
                          size={16}
                          color={(item.attachments?.length || 0) === 0 ? "#FFFFFF" : "#3B82F6"}
                        />
                        <Text style={[
                          styles.uploadButtonInlineText,
                          (item.attachments?.length || 0) === 0 && styles.uploadButtonInlineTextPrimary
                        ]}>
                          {item.attachments && item.attachments.length > 0 ? "Thêm ảnh" : "Upload ảnh"}
                        </Text>
                      </TouchableOpacity>
                    )}
                  </View>
                  {item.attachments && item.attachments.length > 0 ? (
                    <ScrollView
                      horizontal
                      showsHorizontalScrollIndicator={false}
                      style={styles.imagesContainer}
                      contentContainerStyle={styles.imagesScrollContent}
                    >
                      {item.attachments.map((attachment: any, index: number) => {
                        const imageUrl = attachment.file_url ||
                          attachment.url ||
                          attachment.path ||
                          attachment.file_path ||
                          (attachment.file ? attachment.file.url : null);

                        if (!imageUrl) {
                          return null;
                        }

                        return (
                          <View key={attachment.id || index} style={styles.imageWrapper}>
                            <TouchableOpacity
                              style={styles.imageContainer}
                              onPress={() => {
                                setPreviewImage(imageUrl);
                              }}
                              activeOpacity={0.8}
                            >
                              <Image
                                source={{ uri: imageUrl }}
                                style={styles.attachmentImage}
                                resizeMode="cover"
                              />
                              {deletingAttachmentId === attachment.id ? (
                                <View style={styles.deleteImageButton}>
                                  <ActivityIndicator size="small" color="#FFFFFF" />
                                </View>
                              ) : canDeleteAttachment(attachment) ? (
                                <TouchableOpacity
                                  style={styles.deleteImageButton}
                                  onPress={(e) => {
                                    e.stopPropagation();
                                    handleDeleteAttachment(
                                      item.id,
                                      attachment.id,
                                      attachment.original_name || attachment.file_name
                                    );
                                  }}
                                  activeOpacity={0.8}
                                >
                                  <Ionicons name="close-circle" size={20} color="#FFFFFF" />
                                </TouchableOpacity>
                              ) : null}
                            </TouchableOpacity>
                          </View>
                        );
                      })}
                    </ScrollView>
                  ) : (
                    <View style={styles.noImagesContainer}>
                      <Ionicons name="image-outline" size={32} color="#D1D5DB" />
                      <Text style={styles.noImagesText}>Chưa có hình ảnh</Text>
                      {canUploadFiles(item) && (
                        <TouchableOpacity
                          style={styles.uploadButtonInEmpty}
                          onPress={() => handleOpenUploadModal(item.id)}
                        >
                          <Ionicons name="cloud-upload-outline" size={20} color="#3B82F6" />
                          <Text style={styles.uploadButtonInEmptyText}>Nhấn để upload ảnh</Text>
                        </TouchableOpacity>
                      )}
                    </View>
                  )}
                </View>

                {/* Workflow Status with Timeline - Luồng duyệt nghiệm thu */}
                {item.workflow_status && (
                  <View style={styles.workflowStatusContainer}>
                    <View style={styles.workflowHeader}>
                      <View style={[
                        styles.workflowIconContainer,
                        item.workflow_status === 'customer_approved' && styles.workflowIconContainerCompleted
                      ]}>
                        <Ionicons
                          name={item.workflow_status === 'customer_approved' ? "checkmark-done-circle" : "checkmark-done-outline"}
                          size={18}
                          color={item.workflow_status === 'customer_approved' ? "#10B981" : "#3B82F6"}
                        />
                      </View>
                      <Text style={styles.workflowTitle}>Luồng duyệt nghiệm thu</Text>
                    </View>
                    <View style={styles.workflowTimeline}>
                      {/* Connector line background */}
                      <View style={styles.workflowConnectorBackground} />

                      {/* Step 1: Giám sát duyệt */}
                      <View style={styles.workflowStepContainer}>
                        <View style={styles.workflowStepContent}>
                          <View style={[
                            styles.workflowStepIcon,
                            ['submitted', 'supervisor_approved', 'project_manager_approved', 'customer_approved'].includes(item.workflow_status) && styles.workflowStepIconCompleted
                          ]}>
                            <Ionicons
                              name={['submitted', 'supervisor_approved', 'project_manager_approved', 'customer_approved'].includes(item.workflow_status) ? "checkmark" : "eye-outline"}
                              size={16}
                              color={['submitted', 'supervisor_approved', 'project_manager_approved', 'customer_approved'].includes(item.workflow_status) ? "#FFFFFF" : "#6B7280"}
                            />
                          </View>
                          <Text style={[
                            styles.workflowStepLabel,
                            ['submitted', 'supervisor_approved', 'project_manager_approved', 'customer_approved'].includes(item.workflow_status) && styles.workflowStepLabelCompleted
                          ]}>Giám sát</Text>
                          <Text style={styles.workflowStepSubLabel}>Duyệt hạng mục</Text>
                        </View>
                      </View>

                      {/* Connector 1-2 */}
                      <View style={[
                        styles.workflowConnector,
                        ['submitted', 'supervisor_approved', 'project_manager_approved', 'customer_approved'].includes(item.workflow_status) && styles.workflowConnectorActive
                      ]} />

                      {/* Step 2: Khách hàng duyệt (2-cấp flow) */}
                      <View style={styles.workflowStepContainer}>
                        <View style={styles.workflowStepContent}>
                          <View style={[
                            styles.workflowStepIcon,
                            item.workflow_status === 'customer_approved' && styles.workflowStepIconCompleted
                          ]}>
                            <Ionicons
                              name={item.workflow_status === 'customer_approved' ? "checkmark" : "person-outline"}
                              size={16}
                              color={item.workflow_status === 'customer_approved' ? "#FFFFFF" : "#6B7280"}
                            />
                          </View>
                          <Text style={[
                            styles.workflowStepLabel,
                            item.workflow_status === 'customer_approved' && styles.workflowStepLabelCompleted
                          ]}>Khách hàng</Text>
                          <Text style={styles.workflowStepSubLabel}>Duyệt cuối</Text>
                        </View>
                      </View>
                    </View>
                    <View
                      style={[
                        styles.workflowStatusBadge,
                        { backgroundColor: getWorkflowStatusColor(item.workflow_status) + "20" },
                      ]}
                    >
                      <Text
                        style={[
                          styles.workflowStatusText,
                          { color: getWorkflowStatusColor(item.workflow_status) },
                        ]}
                      >
                        {getWorkflowStatusLabel(item.workflow_status)}
                      </Text>
                    </View>
                  </View>
                )}

                {/* Warnings Section - Cảnh báo */}
                {(item.workflow_status === "draft" || item.workflow_status === "rejected") && (item.attachments?.length || 0) === 0 && (
                  <View style={styles.defectsWarningContainer}>
                    <Ionicons name="document-attach-outline" size={16} color="#F59E0B" />
                    <Text style={styles.defectsWarningText}>
                      <Text style={styles.warningBold}>Bắt buộc:</Text> Vui lòng đính kèm hồ sơ nghiệm thu (file PDF/Word/hình ảnh…) trước khi gửi xét duyệt.
                    </Text>
                  </View>
                )}
                {item.task_id && itemDefects[item.id] > 0 && (
                  <View style={styles.defectsWarningContainer}>
                    <Ionicons name="warning-outline" size={16} color="#EF4444" />
                    <Text style={styles.defectsWarningText}>
                      Còn {itemDefects[item.id]} lỗi chưa được xử lý. Vui lòng xử lý tất cả lỗi trước khi duyệt nghiệm thu.
                    </Text>
                  </View>
                )}

                {/* Notes and Status Info */}
                {item.notes && (
                  <View style={styles.notesContainer}>
                    <Text style={styles.notesLabel}>Ghi chú:</Text>
                    <Text style={styles.notesText}>{item.notes}</Text>
                  </View>
                )}

                {item.rejection_reason && (
                  <View style={styles.rejectionContainer}>
                    <Text style={styles.rejectionLabel}>Lý do từ chối:</Text>
                    <Text style={styles.rejectionText}>{item.rejection_reason}</Text>
                  </View>
                )}

                {item.approved_at && (
                  <View style={styles.approvedContainer}>
                    <Ionicons name="checkmark-circle" size={16} color="#10B981" />
                    <Text style={styles.approvedText}>
                      Đã nghiệm thu: {new Date(item.approved_at).toLocaleString("vi-VN")}
                    </Text>
                  </View>
                )}

                {/* Action Buttons Section */}
                <View style={styles.itemActions}>
                  {/* Workflow Actions */}
                  {/* Người tạo hoặc admin có thể gửi duyệt (draft hoặc rejected) */}
                  {(item.workflow_status === "draft" || item.workflow_status === "rejected") &&
                    user?.id &&
                    (item.created_by?.toString() === user.id.toString() || isAdminUser) && (
                      <View style={styles.actionButtonsRow}>
                        <TouchableOpacity
                          style={[
                            styles.actionButton,
                            styles.submitButton,
                          ]}
                          onPress={() => {
                            handleSubmit(item);
                          }}
                        >
                          <Ionicons name="send-outline" size={16} color="#FFFFFF" />
                          <Text style={styles.submitButtonText}>
                            {item.workflow_status === "rejected" ? "Gửi duyệt lại" : "Gửi duyệt"}
                          </Text>
                        </TouchableOpacity>
                        <View style={styles.secondaryActionsRow}>
                          <TouchableOpacity
                            style={styles.iconButton}
                            onPress={() => {
                              setSelectedItem(item);
                              setShowForm(true);
                            }}
                          >
                            <Ionicons name="create-outline" size={18} color="#3B82F6" />
                          </TouchableOpacity>
                          <TouchableOpacity
                            style={styles.iconButton}
                            onPress={() => handleDeleteItem(item.id)}
                          >
                            <Ionicons name="trash-outline" size={18} color="#EF4444" />
                          </TouchableOpacity>
                        </View>
                      </View>
                    )}

                  {/* Supervisor approve - khi submitted */}
                  {item.workflow_status === "submitted" && (isSupervisor || isAdminUser) && (
                    <View style={styles.actionButtonGroup}>
                      <TouchableOpacity
                        style={[
                          styles.actionButton,
                          styles.approveButtonPrimary,
                          itemDefects[item.id] > 0 && styles.disabledButton
                        ]}
                        onPress={() => {
                          if (itemDefects[item.id] > 0) {
                            Alert.alert(
                              "Không thể duyệt",
                              `Còn ${itemDefects[item.id]} lỗi chưa được xử lý. Vui lòng xử lý tất cả lỗi trước khi duyệt nghiệm thu.`
                            );
                            return;
                          }
                          handleSupervisorApprove(item);
                        }}
                        disabled={itemDefects[item.id] > 0}
                      >
                        <Ionicons name="checkmark-circle" size={16} color="#FFFFFF" />
                        <Text style={styles.approveButtonTextPrimary}>Duyệt</Text>
                      </TouchableOpacity>
                      <TouchableOpacity
                        style={[styles.actionButton, styles.rejectButtonSecondary]}
                        onPress={() => handleWorkflowReject(item)}
                      >
                        <Ionicons name="close-circle" size={16} color="#EF4444" />
                        <Text style={styles.rejectButtonTextSecondary}>Từ chối</Text>
                      </TouchableOpacity>
                    </View>
                  )}

                  {/* Customer approve - khi supervisor_approved (2-cấp flow: GS xác nhận → KH duyệt) */}
                  {item.workflow_status === "supervisor_approved" && (isCustomer || isAdminUser) && (
                    <View style={styles.actionButtonGroup}>
                      <TouchableOpacity
                        style={[
                          styles.actionButton,
                          styles.approveButtonPrimary,
                          itemDefects[item.id] > 0 && styles.disabledButton
                        ]}
                        onPress={() => {
                          if (itemDefects[item.id] > 0) {
                            Alert.alert(
                              "Không thể duyệt",
                              `Còn ${itemDefects[item.id]} lỗi chưa được xử lý. Vui lòng xử lý tất cả lỗi trước khi duyệt nghiệm thu.`
                            );
                            return;
                          }
                          handleCustomerApprove(item);
                        }}
                        disabled={itemDefects[item.id] > 0}
                      >
                        <Ionicons name="checkmark-circle" size={16} color="#FFFFFF" />
                        <Text style={styles.approveButtonTextPrimary}>Duyệt cuối</Text>
                      </TouchableOpacity>
                      <TouchableOpacity
                        style={[styles.actionButton, styles.rejectButtonSecondary]}
                        onPress={() => handleWorkflowReject(item)}
                      >
                        <Ionicons name="close-circle" size={16} color="#EF4444" />
                        <Text style={styles.rejectButtonTextSecondary}>Từ chối</Text>
                      </TouchableOpacity>
                    </View>
                  )}

                  {/* Customer approve - khi project_manager_approved (DEPRECATED - cấp 2 đã bãi bỏ) */}
                  {false && item.workflow_status === "project_manager_approved" && (isCustomer || isAdminUser) && (
                    <View style={styles.actionButtonGroup}>
                      <TouchableOpacity
                        style={[
                          styles.actionButton,
                          styles.approveButtonPrimary,
                          itemDefects[item.id] > 0 && styles.disabledButton
                        ]}
                        onPress={() => {
                          if (itemDefects[item.id] > 0) {
                            Alert.alert(
                              "Không thể duyệt",
                              `Còn ${itemDefects[item.id]} lỗi chưa được xử lý. Vui lòng xử lý tất cả lỗi trước khi duyệt nghiệm thu.`
                            );
                            return;
                          }
                          handleCustomerApprove(item);
                        }}
                        disabled={itemDefects[item.id] > 0}
                      >
                        <Ionicons name="checkmark-circle" size={16} color="#FFFFFF" />
                        <Text style={styles.approveButtonTextPrimary}>Duyệt cuối</Text>
                      </TouchableOpacity>
                      <TouchableOpacity
                        style={[styles.actionButton, styles.rejectButtonSecondary]}
                        onPress={() => handleWorkflowReject(item)}
                      >
                        <Ionicons name="close-circle" size={16} color="#EF4444" />
                        <Text style={styles.rejectButtonTextSecondary}>Từ chối</Text>
                      </TouchableOpacity>
                    </View>
                  )}

                  {/* Hoàn duyệt - Revert to draft */}
                  {['pending', 'supervisor_approved', 'project_manager_approved', 'rejected'].includes(item.workflow_status) && (
                    <PermissionGuard permission={Permissions.ACCEPTANCE_REVERT}>
                      <TouchableOpacity
                        style={[styles.actionButton, styles.revertButton]}
                        onPress={() => handleRevertToDraft(item)}
                      >
                        <Ionicons name="reload-outline" size={16} color="#F59E0B" />
                        <Text style={styles.revertButtonText}>Hoàn duyệt</Text>
                      </TouchableOpacity>
                    </PermissionGuard>
                  )}

                  {/* Legacy approval (for backward compatibility) */}
                  {!item.workflow_status && item.can_accept && item.acceptance_status === "pending" && (
                    <View style={styles.actionButtonGroup}>
                      <TouchableOpacity
                        style={[styles.actionButton, styles.approveButtonPrimary]}
                        onPress={() => handleApprove(item)}
                      >
                        <Ionicons name="checkmark-circle" size={16} color="#FFFFFF" />
                        <Text style={styles.approveButtonTextPrimary}>Đạt</Text>
                      </TouchableOpacity>
                      <TouchableOpacity
                        style={[styles.actionButton, styles.rejectButtonSecondary]}
                        onPress={() => handleReject(item)}
                      >
                        <Ionicons name="close-circle" size={16} color="#EF4444" />
                        <Text style={styles.rejectButtonTextSecondary}>Không đạt</Text>
                      </TouchableOpacity>
                    </View>
                  )}
                </View>
              </View>
            ))
          )}
        </View>
      )}

      <AcceptanceItemForm
        visible={showForm}
        item={selectedItem}
        projectId={projectId}
        onClose={() => {
          setShowForm(false);
          setSelectedItem(null);
        }}
        onSubmit={selectedItem ? handleUpdateItem : handleCreateItem}
      />

      {/* Upload Images Modal */}
      <Modal
        visible={uploadModalVisible}
        animationType="slide"
        transparent={true}
        onRequestClose={() => {
          setUploadModalVisible(false);
          setUploadingItemId(null);
          setUploadNotes("");
        }}
      >
        <KeyboardAvoidingView
          behavior={Platform.OS === "ios" ? "padding" : "height"}
          style={styles.modalOverlay}
        >
          <View style={styles.modalContent}>
            <View style={styles.modalHeader}>
              <View style={styles.modalTitleContainer}>
                <Text style={styles.modalTitle}>Upload hình ảnh nghiệm thu</Text>
                {uploadingItemId && (
                  <Text style={styles.modalSubtitle}>
                    {items.find(i => i.id === uploadingItemId)?.name || "Hạng mục"}
                  </Text>
                )}
              </View>
              <TouchableOpacity
                onPress={() => {
                  setUploadModalVisible(false);
                  setUploadingItemId(null);
                  setUploadNotes("");
                }}
                style={styles.closeButton}
              >
                <Ionicons name="close" size={24} color="#1F2937" />
              </TouchableOpacity>
            </View>
            <ScrollView style={styles.modalBody} showsVerticalScrollIndicator={false}>
              <View style={styles.uploadNotesContainer}>
                <Text style={styles.uploadNotesLabel}>
                  Ghi chú (tùy chọn)
                </Text>
                <TextInput
                  style={styles.uploadNotesInput}
                  placeholder="Nhập ghi chú về hình ảnh nghiệm thu..."
                  value={uploadNotes}
                  onChangeText={setUploadNotes}
                  multiline
                  numberOfLines={3}
                  textAlignVertical="top"
                />
              </View>
              <View style={styles.uploaderContainer}>
                <UniversalFileUploader
                  onUploadComplete={handleUploadComplete}
                  multiple={true}
                  accept="image"
                  maxFiles={10}
                />
              </View>
              {uploading && (
                <View style={styles.uploadingContainer}>
                  <ActivityIndicator size="small" color="#3B82F6" />
                  <Text style={styles.uploadingText}>Đang upload...</Text>
                </View>
              )}
            </ScrollView>
          </View>
        </KeyboardAvoidingView>
      </Modal>

      {/* Image Preview Modal */}
      <Modal
        visible={!!previewImage}
        transparent={true}
        animationType="fade"
        onRequestClose={() => setPreviewImage(null)}
      >
        <View style={styles.imagePreviewOverlay}>
          <TouchableOpacity
            style={styles.imagePreviewCloseButton}
            onPress={() => setPreviewImage(null)}
          >
            <Ionicons name="close" size={28} color="#FFFFFF" />
          </TouchableOpacity>
          {previewImage && (
            <Image
              source={{ uri: previewImage }}
              style={styles.imagePreview}
              resizeMode="contain"
            />
          )}
        </View>
      </Modal>
    </View>
  );
}

const styles = StyleSheet.create({
  container: {
    marginTop: 12,
  },
  header: {
    flexDirection: "row",
    justifyContent: "space-between",
    alignItems: "center",
    padding: 12,
    backgroundColor: "#F9FAFB",
    borderRadius: 8,
  },
  headerLeft: {
    flexDirection: "row",
    alignItems: "center",
    gap: 8,
    flex: 1,
  },
  headerTitle: {
    fontSize: 14,
    fontWeight: "600",
    color: "#1F2937",
  },
  completionBadge: {
    paddingHorizontal: 8,
    paddingVertical: 4,
    borderRadius: 12,
  },
  completionText: {
    fontSize: 12,
    fontWeight: "600",
  },
  addButton: {
    padding: 4,
  },
  itemsContainer: {
    marginTop: 8,
    gap: 8,
  },
  emptyContainer: {
    padding: 32,
    alignItems: "center",
    backgroundColor: "#F9FAFB",
    borderRadius: 12,
    marginTop: 8,
  },
  emptyText: {
    fontSize: 15,
    fontWeight: "600",
    color: "#6B7280",
    marginTop: 12,
  },
  emptySubtext: {
    fontSize: 13,
    color: "#9CA3AF",
    marginTop: 4,
    textAlign: "center",
  },
  itemCard: {
    backgroundColor: "#FFFFFF",
    borderRadius: 12,
    padding: 14,
    borderWidth: 1,
    borderColor: "#E5E7EB",
    marginBottom: 10,
    shadowColor: "#000",
    shadowOffset: { width: 0, height: 1 },
    shadowOpacity: 0.05,
    shadowRadius: 2,
    elevation: 2,
  },
  itemHeader: {
    flexDirection: "row",
    justifyContent: "space-between",
    alignItems: "flex-start",
    marginBottom: 8,
  },
  itemHeaderLeft: {
    flexDirection: "row",
    alignItems: "flex-start",
    flex: 1,
    gap: 10,
  },
  statusIndicator: {
    width: 32,
    height: 32,
    borderRadius: 16,
    justifyContent: "center",
    alignItems: "center",
    marginTop: 2,
  },
  statusDot: {
    width: 10,
    height: 10,
    borderRadius: 5,
  },
  itemMeta: {
    marginTop: 4,
  },
  dateInfo: {
    flexDirection: "row",
    alignItems: "center",
    gap: 4,
  },
  itemHeaderRight: {
    flexDirection: "row",
    alignItems: "center",
    gap: 8,
  },
  itemInfo: {
    flex: 1,
  },
  itemName: {
    fontSize: 15,
    fontWeight: "600",
    color: "#1F2937",
    marginBottom: 4,
  },
  itemDates: {
    fontSize: 12,
    color: "#6B7280",
  },
  statusBadge: {
    paddingHorizontal: 8,
    paddingVertical: 4,
    borderRadius: 12,
  },
  statusText: {
    fontSize: 11,
    fontWeight: "600",
  },
  descriptionContainer: {
    marginTop: 8,
    marginBottom: 12,
  },
  itemDescription: {
    fontSize: 13,
    color: "#6B7280",
    lineHeight: 20,
  },
  notesContainer: {
    backgroundColor: "#F9FAFB",
    padding: 12,
    borderRadius: 8,
    marginTop: 12,
    marginBottom: 8,
    borderWidth: 1,
    borderColor: "#E5E7EB",
  },
  notesLabel: {
    fontSize: 12,
    fontWeight: "600",
    color: "#6B7280",
    marginBottom: 4,
  },
  notesText: {
    fontSize: 13,
    color: "#1F2937",
  },
  rejectionContainer: {
    backgroundColor: "#FEF2F2",
    padding: 12,
    borderRadius: 8,
    marginTop: 12,
    marginBottom: 8,
    borderWidth: 1,
    borderColor: "#FECACA",
  },
  rejectionLabel: {
    fontSize: 12,
    fontWeight: "600",
    color: "#EF4444",
    marginBottom: 4,
  },
  rejectionText: {
    fontSize: 13,
    color: "#DC2626",
  },
  approvedContainer: {
    flexDirection: "row",
    alignItems: "center",
    gap: 6,
    marginTop: 8,
    padding: 10,
    backgroundColor: "#F0FDF4",
    borderRadius: 8,
    borderWidth: 1,
    borderColor: "#BBF7D0",
  },
  approvedText: {
    fontSize: 13,
    color: "#10B981",
    fontWeight: "500",
  },
  itemActions: {
    marginTop: 16,
    paddingTop: 16,
    borderTopWidth: 1,
    borderTopColor: "#E5E7EB",
  },
  actionButtonsRow: {
    flexDirection: "row",
    alignItems: "center",
    gap: 8,
  },
  secondaryActionsRow: {
    flexDirection: "row",
    alignItems: "center",
    gap: 4,
    marginLeft: "auto",
  },
  iconButton: {
    padding: 8,
    borderRadius: 6,
    backgroundColor: "#F9FAFB",
  },
  actionButtonGroup: {
    flexDirection: "row",
    gap: 8,
  },
  actionButton: {
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "center",
    gap: 6,
    paddingHorizontal: 16,
    paddingVertical: 10,
    borderRadius: 8,
    flex: 1,
  },
  submitButton: {
    backgroundColor: "#3B82F6",
  },
  submitButtonText: {
    fontSize: 14,
    fontWeight: "600",
    color: "#FFFFFF",
  },
  approveButtonPrimary: {
    backgroundColor: "#10B981",
  },
  approveButtonTextPrimary: {
    fontSize: 14,
    fontWeight: "600",
    color: "#FFFFFF",
  },
  rejectButtonSecondary: {
    backgroundColor: "#FFFFFF",
    borderWidth: 1,
    borderColor: "#EF4444",
  },
  rejectButtonTextSecondary: {
    fontSize: 14,
    fontWeight: "600",
    color: "#EF4444",
  },
  revertButton: {
    backgroundColor: "#FFFBEB",
    borderWidth: 1,
    borderColor: "#F59E0B",
    marginTop: 8,
  },
  revertButtonText: {
    fontSize: 14,
    fontWeight: "600",
    color: "#F59E0B",
  },
  editButton: {
    padding: 6,
  },
  deleteButton: {
    padding: 6,
  },
  infoRow: {
    flexDirection: "row",
    flexWrap: "wrap",
    gap: 12,
    marginTop: 8,
    marginBottom: 12,
  },
  infoItem: {
    flexDirection: "row",
    alignItems: "center",
    gap: 6,
  },
  infoText: {
    fontSize: 12,
    color: "#6B7280",
  },
  taskProgressContainer: {
    flex: 1,
    marginBottom: 8,
  },
  taskProgressInfo: {
    flexDirection: "row",
    alignItems: "center",
    gap: 8,
    marginTop: 6,
  },
  taskProgressBarContainer: {
    flex: 1,
    height: 6,
    backgroundColor: "#E5E7EB",
    borderRadius: 3,
    overflow: "hidden",
  },
  taskProgressBar: {
    height: "100%",
    backgroundColor: "#3B82F6",
    borderRadius: 3,
  },
  taskProgressText: {
    fontSize: 11,
    fontWeight: "600",
    color: "#3B82F6",
    minWidth: 35,
    textAlign: "right",
  },
  workflowStatusContainer: {
    marginTop: 16,
    marginBottom: 12,
    padding: 14,
    backgroundColor: "#F9FAFB",
    borderRadius: 8,
    borderWidth: 1,
    borderColor: "#E5E7EB",
  },
  workflowHeader: {
    flexDirection: "row",
    alignItems: "center",
    gap: 10,
    marginBottom: 12,
  },
  workflowIconContainer: {
    width: 32,
    height: 32,
    borderRadius: 8,
    backgroundColor: "#EFF6FF",
    justifyContent: "center",
    alignItems: "center",
    borderWidth: 2,
    borderColor: "#DBEAFE",
  },
  workflowIconContainerCompleted: {
    backgroundColor: "#F0FDF4",
    borderColor: "#BBF7D0",
  },
  workflowTitle: {
    fontSize: 14,
    fontWeight: "600",
    color: "#1F2937",
    flex: 1,
  },
  workflowTimeline: {
    flexDirection: "row",
    alignItems: "center",
    marginBottom: 12,
    paddingVertical: 8,
    position: "relative",
  },
  workflowConnectorBackground: {
    position: "absolute",
    top: "50%",
    left: 0,
    right: 0,
    height: 2,
    backgroundColor: "#E5E7EB",
    zIndex: 0,
    marginTop: -1,
  },
  workflowConnector: {
    flex: 1,
    height: 2,
    backgroundColor: "#E5E7EB",
    marginHorizontal: 4,
    zIndex: 1,
  },
  workflowConnectorActive: {
    backgroundColor: "#10B981",
  },
  workflowStepContainer: {
    alignItems: "center",
    zIndex: 2,
    minWidth: 60,
  },
  workflowStepContent: {
    alignItems: "center",
  },
  workflowStepIcon: {
    width: 36,
    height: 36,
    borderRadius: 18,
    backgroundColor: "#FFFFFF",
    borderWidth: 2,
    borderColor: "#E5E7EB",
    justifyContent: "center",
    alignItems: "center",
    marginBottom: 6,
    shadowColor: "#000",
    shadowOffset: { width: 0, height: 1 },
    shadowOpacity: 0.1,
    shadowRadius: 2,
    elevation: 2,
  },
  workflowStepIconCompleted: {
    backgroundColor: "#10B981",
    borderColor: "#10B981",
  },
  workflowStepLabel: {
    fontSize: 11,
    color: "#6B7280",
    textAlign: "center",
    fontWeight: "500",
  },
  workflowStepLabelCompleted: {
    color: "#10B981",
    fontWeight: "600",
  },
  workflowStepSubLabel: {
    fontSize: 10,
    color: "#9CA3AF",
    textAlign: "center",
    marginTop: 2,
    lineHeight: 14,
  },
  workflowStatusBadge: {
    paddingHorizontal: 12,
    paddingVertical: 6,
    borderRadius: 12,
    alignSelf: "flex-start",
  },
  workflowStatusText: {
    fontSize: 12,
    fontWeight: "600",
  },
  standardContainer: {
    marginTop: 12,
    marginBottom: 8,
    padding: 12,
    backgroundColor: "#F9FAFB",
    borderRadius: 8,
    borderWidth: 1,
    borderColor: "#E5E7EB",
  },
  standardLabel: {
    fontSize: 12,
    fontWeight: "600",
    color: "#6B7280",
    marginBottom: 4,
  },
  standardText: {
    fontSize: 14,
    color: "#1F2937",
    lineHeight: 20,
  },
  pickerOverlay: {
    position: "absolute",
    top: 0,
    left: 0,
    right: 0,
    bottom: 0,
    backgroundColor: "rgba(0, 0, 0, 0.5)",
    zIndex: 9999,
    elevation: 9999,
    justifyContent: "center",
    alignItems: "center",
  },
  pickerContainer: {
    backgroundColor: "#FFFFFF",
    borderRadius: 12,
    width: "90%",
    maxHeight: "70%",
    elevation: 5,
    shadowColor: "#000",
    shadowOffset: { width: 0, height: 2 },
    shadowOpacity: 0.25,
    shadowRadius: 3.84,
  },
  pickerHeader: {
    flexDirection: "row",
    justifyContent: "space-between",
    alignItems: "center",
    padding: 16,
    borderBottomWidth: 1,
    borderBottomColor: "#E5E7EB",
  },
  pickerTitle: {
    fontSize: 18,
    fontWeight: "600",
    color: "#1F2937",
  },
  pickerList: {
    maxHeight: 400,
  },
  pickerOption: {
    padding: 16,
    borderBottomWidth: 1,
    borderBottomColor: "#E5E7EB",
  },
  pickerOptionActive: {
    backgroundColor: "#EFF6FF",
  },
  pickerOptionText: {
    fontSize: 16,
    color: "#1F2937",
  },
  pickerOptionTextActive: {
    color: "#3B82F6",
    fontWeight: "600",
  },
  attachmentsSection: {
    marginTop: 16,
    paddingTop: 16,
    borderTopWidth: 1,
    borderTopColor: "#E5E7EB",
  },
  attachmentsHeader: {
    flexDirection: "row",
    justifyContent: "space-between",
    alignItems: "center",
    marginBottom: 8,
  },
  attachmentsHeaderLeft: {
    flexDirection: "row",
    alignItems: "flex-start",
    gap: 10,
    flex: 1,
  },
  attachmentsIconContainer: {
    width: 36,
    height: 36,
    borderRadius: 8,
    backgroundColor: "#EFF6FF",
    justifyContent: "center",
    alignItems: "center",
    marginTop: 2,
    borderWidth: 2,
    borderColor: "#DBEAFE",
  },
  attachmentsIconContainerCompleted: {
    backgroundColor: "#F0FDF4",
    borderColor: "#BBF7D0",
  },
  attachmentsTitleContainer: {
    flex: 1,
  },
  attachmentsTitle: {
    fontSize: 14,
    fontWeight: "600",
    color: "#1F2937",
    marginBottom: 2,
  },
  attachmentsSubtitle: {
    fontSize: 12,
    color: "#6B7280",
    lineHeight: 16,
  },
  uploadButtonInline: {
    flexDirection: "row",
    alignItems: "center",
    gap: 6,
    paddingHorizontal: 12,
    paddingVertical: 8,
    backgroundColor: "#EFF6FF",
    borderRadius: 8,
    borderWidth: 1,
    borderColor: "#DBEAFE",
  },
  uploadButtonInlinePrimary: {
    backgroundColor: "#3B82F6",
    borderColor: "#3B82F6",
  },
  uploadButtonInlineText: {
    fontSize: 13,
    fontWeight: "600",
    color: "#3B82F6",
  },
  uploadButtonInlineTextPrimary: {
    color: "#FFFFFF",
  },
  uploadButton: {
    flexDirection: "row",
    alignItems: "center",
    gap: 6,
    marginTop: 12,
    padding: 10,
    backgroundColor: "#EFF6FF",
    borderRadius: 8,
    alignSelf: "center",
  },
  uploadButtonText: {
    fontSize: 14,
    color: "#3B82F6",
    fontWeight: "500",
  },
  imagesContainer: {
    marginTop: 8,
  },
  imagesScrollContent: {
    paddingRight: 12,
  },
  imageWrapper: {
    marginRight: 12,
    position: "relative",
  },
  imageContainer: {
    position: "relative",
    borderRadius: 8,
    overflow: "hidden",
  },
  attachmentImage: {
    width: 80,
    height: 80,
    borderRadius: 8,
    backgroundColor: "#F3F4F6",
  },
  deleteImageButton: {
    position: "absolute",
    top: 4,
    right: 4,
    backgroundColor: "rgba(239, 68, 68, 0.9)",
    borderRadius: 12,
    width: 24,
    height: 24,
    justifyContent: "center",
    alignItems: "center",
    shadowColor: "#000",
    shadowOffset: { width: 0, height: 2 },
    shadowOpacity: 0.3,
    shadowRadius: 3,
    elevation: 4,
    borderWidth: 1.5,
    borderColor: "#FFFFFF",
  },
  imageOverlay: {
    position: "absolute",
    top: 0,
    left: 0,
    right: 0,
    bottom: 0,
    backgroundColor: "rgba(0, 0, 0, 0.3)",
    justifyContent: "center",
    alignItems: "center",
    borderRadius: 8,
  },
  noImagesContainer: {
    alignItems: "center",
    justifyContent: "center",
    paddingVertical: 16,
    marginTop: 8,
  },
  noImagesText: {
    fontSize: 12,
    color: "#9CA3AF",
    marginTop: 8,
  },
  uploadButtonInEmpty: {
    flexDirection: "row",
    alignItems: "center",
    gap: 8,
    marginTop: 12,
    paddingHorizontal: 16,
    paddingVertical: 10,
    backgroundColor: "#EFF6FF",
    borderRadius: 8,
    borderWidth: 1,
    borderColor: "#DBEAFE",
    borderStyle: "dashed",
  },
  uploadButtonInEmptyText: {
    fontSize: 13,
    fontWeight: "600",
    color: "#3B82F6",
  },
  modalOverlay: {
    flex: 1,
    backgroundColor: "rgba(0, 0, 0, 0.5)",
    justifyContent: "flex-end",
  },
  modalContent: {
    backgroundColor: "#FFFFFF",
    borderTopLeftRadius: 20,
    borderTopRightRadius: 20,
    maxHeight: "90%",
  },
  modalHeader: {
    flexDirection: "row",
    justifyContent: "space-between",
    alignItems: "center",
    padding: 20,
    borderBottomWidth: 1,
    borderBottomColor: "#E5E7EB",
  },
  modalTitleContainer: {
    flex: 1,
  },
  modalTitle: {
    fontSize: 18,
    fontWeight: "700",
    color: "#1F2937",
    marginBottom: 4,
  },
  modalSubtitle: {
    fontSize: 13,
    color: "#6B7280",
    marginTop: 2,
  },
  closeButton: {
    padding: 4,
  },
  modalBody: {
    padding: 20,
  },
  uploadNotesContainer: {
    marginBottom: 20,
  },
  uploadNotesLabel: {
    fontSize: 14,
    fontWeight: "600",
    color: "#1F2937",
    marginBottom: 8,
  },
  uploadNotesInput: {
    borderWidth: 1,
    borderColor: "#D1D5DB",
    borderRadius: 8,
    padding: 12,
    fontSize: 14,
    color: "#1F2937",
    backgroundColor: "#FFFFFF",
    minHeight: 80,
    textAlignVertical: "top",
  },
  uploaderContainer: {
    marginBottom: 16,
  },
  uploadingContainer: {
    flexDirection: "row",
    alignItems: "center",
    justifyContent: "center",
    gap: 8,
    marginTop: 16,
  },
  uploadingText: {
    fontSize: 14,
    color: "#6B7280",
  },
  imagePreviewOverlay: {
    flex: 1,
    backgroundColor: "rgba(0, 0, 0, 0.9)",
    justifyContent: "center",
    alignItems: "center",
  },
  imagePreviewCloseButton: {
    position: "absolute",
    top: 50,
    right: 20,
    zIndex: 1,
    padding: 8,
    backgroundColor: "rgba(0, 0, 0, 0.5)",
    borderRadius: 20,
  },
  imagePreview: {
    width: "100%",
    height: "100%",
  },
  defectsWarningContainer: {
    flexDirection: "row",
    alignItems: "center",
    gap: 10,
    marginTop: 12,
    marginBottom: 8,
    padding: 12,
    backgroundColor: "#FEF2F2",
    borderRadius: 8,
    borderWidth: 1,
    borderColor: "#FECACA",
  },
  defectsWarningText: {
    flex: 1,
    fontSize: 13,
    color: "#DC2626",
    lineHeight: 18,
  },
  warningBold: {
    fontWeight: "700",
    color: "#DC2626",
  },
  progressWarningContainer: {
    flexDirection: "row",
    alignItems: "center",
    gap: 8,
    marginTop: 8,
    padding: 12,
    backgroundColor: "#FFFBEB",
    borderRadius: 8,
    borderWidth: 1,
    borderColor: "#FDE68A",
  },
  progressWarningText: {
    flex: 1,
    fontSize: 13,
    color: "#92400E",
    lineHeight: 18,
  },
  disabledButton: {
    opacity: 0.5,
  },
});

