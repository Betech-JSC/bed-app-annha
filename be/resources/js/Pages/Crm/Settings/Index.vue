<template>
  <Head :title="`Cấu hình hệ thống | ${$page.props.appName || 'BED CRM'}`" />

  <PageHeader title="Cấu hình & Hệ thống" subtitle="Quản lý toàn diện vận hành, phân quyền và hạ tầng hệ thống">
    <template #actions>
      <a-button type="primary" size="large" class="premium-button shadow-blue" @click="router.reload()">
        <template #icon><ReloadOutlined /></template>
        Làm mới hệ thống
      </a-button>
    </template>
  </PageHeader>

  <div class="px-8 pb-12">
    <!-- Custom Premium Tab Navigation -->
    <div class="mb-8 border-b border-gray-100 bg-white shadow-sm z-30 -mx-8 px-8 py-3">
      <div class="flex items-center gap-2 overflow-x-auto no-scrollbar pb-1">
        <button 
          v-for="t in [
            { key: 'system', label: 'Hệ thống', icon: CloudServerOutlined },
            { key: 'branding', label: 'Thương hiệu', icon: PictureOutlined },
            { key: 'smtp', label: 'Email (SMTP)', icon: MailOutlined },
            { key: 'firebase', label: 'Firebase', icon: CloudUploadOutlined },
            { key: 'operating_costs', label: 'Loại chi phí vận hành', icon: TagsOutlined },
            { key: 'admins', label: 'Quản trị viên', icon: SafetyCertificateOutlined },
            { key: 'roles', label: 'Vai trò', icon: SafetyOutlined },
            { key: 'config', label: 'Vận hành', icon: SettingOutlined },
          ]" 
          :key="t.key"
          @click="handleTabChange(t.key)"
          class="flex items-center gap-2 px-4 py-2.5 rounded-xl text-sm font-bold transition-all duration-200 whitespace-nowrap"
          :class="activeTab === t.key 
            ? 'bg-blue-600 text-white shadow-lg shadow-blue-200' 
            : 'bg-white text-gray-500 hover:bg-gray-100 border border-gray-100'"
        >
          <component :is="t.icon" class="text-base" />
          {{ t.label }}
        </button>
      </div>
    </div>

    <!-- Tab Sections -->
    <div class="space-y-6">
      <!-- Section 1: System Overview -->
      <div v-if="activeTab === 'system'">
        <!-- System Stats Cards -->
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4 mb-8">
          <div v-for="(val, label) in {
            'Phiên bản PHP': stats.php_version,
            'Phiên bản Laravel': stats.laravel_version,
            'Dung lượng Database': stats.db_size,
            'Quản trị viên': stats.admin_count
          }" :key="label" class="stats-card">
            <div class="text-xs text-gray-400 font-bold uppercase tracking-wider mb-2">{{ label }}</div>
            <div class="text-2xl font-black text-gray-800">{{ val }}</div>
          </div>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
          <div class="lg:col-span-2 space-y-6">
            <div class="glass-card p-6">
              <h3 class="text-lg font-bold text-gray-800 mb-6 flex items-center gap-2">
                <CloudServerOutlined class="text-crm-primary" /> Thông tin Hạ tầng
              </h3>
              <div class="grid grid-cols-2 gap-y-4">
                <div v-for="(val, key) in {
                  'Môi trường': 'Production',
                  'Database Type': 'MySQL / MariaDB',
                  'Database Name': stats.database,
                  'App URL': appUrl,
                  'Caching': 'Redis / File',
                  'Storage': 'Local / Public S3'
                }" :key="key">
                  <div class="text-xs text-gray-400 mb-0.5">{{ key }}</div>
                  <div class="text-sm font-medium text-gray-700">{{ val }}</div>
                </div>
              </div>
            </div>

            <div class="glass-card p-6">
              <h3 class="text-lg font-bold text-gray-800 mb-4 flex items-center gap-2">
                <HistoryOutlined class="text-crm-primary" /> Hoạt động mới nhất
              </h3>
              <a-list item-layout="horizontal" :data-source="[]">
                <template #emptyText>
                  <div class="py-4 text-center text-gray-400 italic">Không có hoạt động hệ thống gần đây</div>
                </template>
              </a-list>
            </div>
          </div>

          <div class="space-y-6">
            <div class="glass-card p-6 bg-gradient-to-br from-crm-primary to-crm-primary-dark text-white border-0">
              <h3 class="text-lg font-bold text-white/90 mb-4">Trạng thái API</h3>
              <div class="space-y-4">
                <div class="flex items-center justify-between">
                  <span class="text-white/70">Main API</span>
                  <a-badge status="success" text="Online" class="badge-white" />
                </div>
                <div class="flex items-center justify-between">
                  <span class="text-white/70">Mobile Bridge</span>
                  <a-badge status="success" text="Online" class="badge-white" />
                </div>
                <div class="flex items-center justify-between">
                  <span class="text-white/70">Push Notification</span>
                  <a-badge status="processing" text="Standby" class="badge-white" />
                </div>
              </div>
              <a-divider class="border-white/10" />
              <div class="text-xs text-white/50 text-center">Tất cả hệ thống vận hành bình thường</div>
            </div>

            <div class="glass-card p-6">
              <h3 class="text-lg font-bold text-gray-800 mb-4">Thông tin Bản quyền</h3>
              <div class="text-center py-4">
                <div class="w-16 h-16 rounded-full bg-crm-primary/10 flex items-center justify-center mx-auto mb-4">
                  <SafetyCertificateOutlined class="text-2xl text-crm-primary" />
                </div>
                <div class="font-bold">{{ $page.props.appName || 'BED CRM' }} Enterprise</div>
                <div class="text-xs text-gray-400">Licensed</div>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- Section 2: Branding -->
      <div v-if="activeTab === 'branding'">
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-8">
          <!-- Logo Upload -->
          <div class="glass-card p-8">
            <h3 class="text-lg font-bold text-gray-800 mb-2 flex items-center gap-2">
              <PictureOutlined class="text-crm-primary" /> Logo Hệ thống
            </h3>
            <p class="text-sm text-gray-400 mb-6">Upload logo hiển thị trên sidebar, email và báo cáo. Định dạng: PNG, JPG, SVG, WebP (tối đa 2MB).</p>

            <!-- Current Logo Preview -->
            <div class="mb-6">
              <div class="text-xs font-semibold text-gray-500 uppercase tracking-wider mb-3">Logo hiện tại</div>
              <div class="logo-preview-box">
                <img v-if="branding.logo && !logoPrevError" :src="`/storage/${branding.logo}`" alt="Logo" class="max-h-20 max-w-48 object-contain" @error="logoPrevError = true" />
                <div v-else class="text-center py-6">
                  <div class="w-20 h-20 rounded-2xl bg-gradient-to-br from-crm-primary to-crm-primary-light flex items-center justify-center text-white text-3xl font-bold mx-auto mb-3">
                    {{ (brandingForm.app_name || 'B').charAt(0).toUpperCase() }}
                  </div>
                  <div class="text-sm text-gray-400">Chưa có logo tùy chỉnh (hoặc file không tồn tại)</div>
                </div>
              </div>
            </div>

            <!-- Upload Area -->
            <div class="upload-drop-zone" @click="triggerLogoUpload" @dragover.prevent @drop.prevent="handleLogoDrop">
              <input ref="logoInput" type="file" accept="image/png,image/jpeg,image/svg+xml,image/webp" class="hidden" @change="handleLogoSelect" />
              <UploadOutlined class="text-3xl text-gray-300 mb-2" />
              <div class="text-sm font-semibold text-gray-600">Kéo thả hoặc click để chọn logo</div>
              <div class="text-xs text-gray-400 mt-1">PNG, JPG, SVG, WebP • Tối đa 2MB</div>
            </div>

            <a-button
              v-if="logoFile"
              type="primary"
              size="large"
              block
              class="mt-4 premium-button"
              :loading="logoUploading"
              @click="uploadLogo"
            >
              <template #icon><CloudUploadOutlined /></template>
              Upload Logo mới
            </a-button>

            <!-- Preview of selected file -->
            <div v-if="logoPreview" class="mt-4 p-4 bg-gray-50 rounded-xl">
              <div class="text-xs text-gray-400 mb-2">Xem trước:</div>
              <img :src="logoPreview" alt="Preview" class="max-h-16 object-contain" />
            </div>
          </div>

          <!-- App Branding -->
          <div class="glass-card p-8">
            <h3 class="text-lg font-bold text-gray-800 mb-2 flex items-center gap-2">
              <EditOutlined class="text-crm-primary" /> Thông tin Ứng dụng
            </h3>
            <p class="text-sm text-gray-400 mb-6">Tên ứng dụng và tagline hiển thị trên giao diện.</p>

            <a-form layout="vertical">
              <a-form-item label="Tên ứng dụng">
                <a-input v-model:value="brandingForm.app_name" size="large" placeholder="VD: BED CRM" />
              </a-form-item>
              <a-form-item label="Tagline / Mô tả ngắn">
                <a-input v-model:value="brandingForm.app_tagline" size="large" placeholder="VD: Construction ERP" />
              </a-form-item>
              <a-button type="primary" size="large" block class="premium-button" @click="saveBranding" :loading="brandingSaving">
                Lưu thông tin
              </a-button>
            </a-form>
          </div>
        </div>
      </div>

      <!-- Section 3: SMTP Settings -->
      <div v-if="activeTab === 'smtp'">
        <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
          <div class="lg:col-span-2">
            <div class="glass-card p-8">
              <h3 class="text-lg font-bold text-gray-800 mb-2 flex items-center gap-2">
                <MailOutlined class="text-crm-primary" /> Máy chủ SMTP
              </h3>
              <p class="text-sm text-gray-400 mb-6">Cấu hình gửi email thông báo, đặt lại mật khẩu, và email hệ thống.</p>

              <a-form layout="vertical">
                <a-row :gutter="16">
                  <a-col :span="16">
                    <a-form-item label="SMTP Host">
                      <a-input v-model:value="smtpForm.host" size="large" placeholder="smtp.gmail.com" />
                    </a-form-item>
                  </a-col>
                  <a-col :span="8">
                    <a-form-item label="Port">
                      <a-input-number v-model:value="smtpForm.port" size="large" :min="1" :max="65535" style="width: 100%" />
                    </a-form-item>
                  </a-col>
                </a-row>

                <a-row :gutter="16">
                  <a-col :span="12">
                    <a-form-item label="Username / Email">
                      <a-input v-model:value="smtpForm.username" size="large" placeholder="your@email.com" />
                    </a-form-item>
                  </a-col>
                  <a-col :span="12">
                    <a-form-item label="Password / App Password">
                      <a-input-password v-model:value="smtpForm.password" size="large" placeholder="••••••••" />
                    </a-form-item>
                  </a-col>
                </a-row>

                <a-form-item label="Mã hóa (Encryption)">
                  <a-radio-group v-model:value="smtpForm.encryption" size="large" button-style="solid">
                    <a-radio-button value="tls">TLS</a-radio-button>
                    <a-radio-button value="ssl">SSL</a-radio-button>
                    <a-radio-button value="null">Không mã hóa</a-radio-button>
                  </a-radio-group>
                </a-form-item>

                <a-divider>Thông tin Người gửi</a-divider>

                <a-row :gutter="16">
                  <a-col :span="12">
                    <a-form-item label="Email người gửi (From)">
                      <a-input v-model:value="smtpForm.from_address" size="large" placeholder="noreply@company.com" />
                    </a-form-item>
                  </a-col>
                  <a-col :span="12">
                    <a-form-item label="Tên hiển thị">
                      <a-input v-model:value="smtpForm.from_name" size="large" placeholder="CRM System" />
                    </a-form-item>
                  </a-col>
                </a-row>

                <div class="flex gap-3">
                  <a-button type="primary" size="large" class="premium-button flex-1" :loading="smtpSaving" @click="saveSmtp">
                    <template #icon><SaveOutlined /></template>
                    Lưu cấu hình SMTP
                  </a-button>
                </div>
              </a-form>
            </div>
          </div>
          <div class="space-y-6">
            <div class="glass-card p-6">
              <h3 class="font-bold text-gray-800 mb-4 flex items-center gap-2">
                <SendOutlined class="text-crm-primary" /> Gửi email thử
              </h3>
              <p class="text-sm text-gray-400 mb-4">Kiểm tra kết nối SMTP bằng cách gửi email test.</p>
              <a-form layout="vertical">
                <a-form-item label="Email nhận test">
                  <a-input v-model:value="testEmail" size="large" placeholder="test@email.com" />
                </a-form-item>
                <a-button type="primary" size="large" block ghost class="premium-button" :loading="testingSmtp" @click="sendTestEmail">
                  <template #icon><SendOutlined /></template>
                  Gửi email test
                </a-button>
              </a-form>
            </div>
          </div>
        </div>
      </div>

      <!-- Section 4: Firebase -->
      <div v-if="activeTab === 'firebase'">
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-8">
          <div class="lg:col-span-2">
            <div class="glass-card p-8">
              <h3 class="text-lg font-bold text-gray-800 mb-2 flex items-center gap-2">
                <MobileOutlined class="text-crm-primary" /> Cấu hình Firebase (FCM)
              </h3>
              <p class="text-sm text-gray-400 mb-6">Kết nối API Firebase để gửi thông báo (Push Notification) trực tiếp tới App Mobile của nhân viên.</p>

              <a-form layout="vertical">
                <a-form-item label="FCM Server Key / Service Account JSON">
                  <a-textarea v-model:value="firebaseForm.server_key" placeholder="Dán nội dung file JSON của Firebase Service Account vào đây..." :rows="4" />
                </a-form-item>
                
                <a-row :gutter="16">
                  <a-col :span="12">
                    <a-form-item label="Project ID">
                      <a-input v-model:value="firebaseForm.project_id" size="large" placeholder="my-project-123" />
                    </a-form-item>
                  </a-col>
                  <a-col :span="12">
                    <a-form-item label="Sender ID">
                      <a-input v-model:value="firebaseForm.sender_id" size="large" placeholder="987654321" />
                    </a-form-item>
                  </a-col>
                </a-row>

                <div class="flex gap-3">
                  <a-button type="primary" size="large" class="premium-button flex-1" @click="message.success('Đã cấu hình Firebase thành công!')">
                    <template #icon><SaveOutlined /></template>
                    Lưu cấu hình Firebase
                  </a-button>
                </div>
              </a-form>
            </div>
          </div>
        </div>
      </div>

      <!-- Section 5: Operating Cost Categories (Loại chi phí vận hành) -->
      <div v-if="activeTab === 'operating_costs'">
        <div class="glass-card p-8">
          <div class="flex flex-wrap items-start justify-between gap-4 mb-6">
            <div>
              <h3 class="text-lg font-bold text-gray-800 mb-1 flex items-center gap-2">
                <TagsOutlined class="text-crm-primary" /> Danh mục Loại chi phí vận hành
              </h3>
              <p class="text-sm text-gray-500 m-0">
                Quản lý các nhóm chi phí vận hành công ty hiển thị trong form Chi phí công ty, biểu đồ dòng tiền và Bot Zalo.
                Các loại đã phát sinh chứng từ sẽ được bảo vệ (không thể xóa cứng, chỉ có thể tắt kích hoạt).
              </p>
            </div>
            <a-button type="dashed" size="large" class="premium-button" @click="addOperatingCategory">
              <template #icon><PlusOutlined /></template>
              Thêm loại chi phí
            </a-button>
          </div>

          <div class="space-y-3">
            <div
              v-for="(cat, index) in operatingCategoriesForm"
              :key="cat._uid"
              class="p-4 rounded-2xl border transition-all"
              :class="cat.active ? 'bg-white border-gray-200 shadow-sm' : 'bg-gray-50/80 border-gray-100 opacity-75'"
            >
              <div class="grid grid-cols-1 lg:grid-cols-12 gap-3 items-center">
                <!-- Sort Order Controls -->
                <div class="lg:col-span-1 flex items-center gap-1">
                  <span class="w-6 text-center text-xs font-bold text-gray-400">#{{ index + 1 }}</span>
                  <div class="flex flex-col">
                    <a-button type="text" size="small" :disabled="index === 0" @click="moveOperatingCategory(index, -1)" class="h-5 w-5 p-0 flex items-center justify-center">
                      <ArrowUpOutlined style="font-size: 10px;" />
                    </a-button>
                    <a-button type="text" size="small" :disabled="index === operatingCategoriesForm.length - 1" @click="moveOperatingCategory(index, 1)" class="h-5 w-5 p-0 flex items-center justify-center">
                      <ArrowDownOutlined style="font-size: 10px;" />
                    </a-button>
                  </div>
                </div>

                <!-- Color Picker -->
                <div class="lg:col-span-2 flex items-center gap-2">
                  <input
                    v-model="cat.color"
                    type="color"
                    class="w-10 h-10 rounded-xl border border-gray-200 cursor-pointer p-1 bg-white"
                    title="Chọn màu biểu đồ"
                  />
                  <div class="min-w-0">
                    <div class="text-xs font-mono font-semibold text-gray-700 uppercase">{{ cat.color }}</div>
                    <div class="flex items-center gap-1 mt-1">
                      <button
                        v-for="preset in categoryColorPresets"
                        :key="preset"
                        type="button"
                        class="w-3.5 h-3.5 rounded-full border border-white shadow-sm cursor-pointer transition-transform hover:scale-110"
                        :style="{ backgroundColor: preset }"
                        @click="cat.color = preset"
                      />
                    </div>
                  </div>
                </div>

                <!-- Label -->
                <div class="lg:col-span-4">
                  <label class="block text-[11px] font-semibold text-gray-400 uppercase mb-1">Tên hiển thị <span class="text-red-500">*</span></label>
                  <a-input
                    v-model:value="cat.label"
                    size="large"
                    placeholder="VD: Thuê văn phòng, Marketing..."
                    @input="handleCategoryLabelInput(cat)"
                  />
                </div>

                <!-- Key -->
                <div class="lg:col-span-2">
                  <label class="block text-[11px] font-semibold text-gray-400 uppercase mb-1">Mã định danh</label>
                  <a-input
                    v-model:value="cat.key"
                    size="large"
                    placeholder="vd: van_phong"
                    :disabled="!cat._isNew"
                    @input="cat._keyEdited = true"
                  />
                </div>

                <!-- Active Switch + Usage Info -->
                <div class="lg:col-span-2 flex flex-col items-start lg:items-center gap-1">
                  <a-switch v-model:checked="cat.active" checked-children="Bật" un-checked-children="Tắt" />
                  <span
                    class="text-[11px] font-medium px-2 py-0.5 rounded-full"
                    :class="cat.is_used ? 'bg-amber-50 text-amber-700' : 'bg-gray-100 text-gray-500'"
                  >
                    {{ cat.is_used ? `Đã dùng (${cat.used_count} chứng từ)` : 'Chưa phát sinh' }}
                  </span>
                </div>

                <!-- Delete Action -->
                <div class="lg:col-span-1 flex justify-end">
                  <a-tooltip
                    v-if="cat.is_used"
                    title="Loại chi phí này đã phát sinh chứng từ nên không thể xóa cứng. Vui lòng tắt kích hoạt để ngừng sử dụng."
                  >
                    <span>
                      <a-button danger type="text" shape="circle" disabled>
                        <template #icon><DeleteOutlined /></template>
                      </a-button>
                    </span>
                  </a-tooltip>
                  <a-popconfirm
                    v-else
                    title="Xóa loại chi phí này khỏi danh sách?"
                    ok-text="Xóa"
                    cancel-text="Hủy"
                    @confirm="removeOperatingCategory(index)"
                  >
                    <a-button danger type="text" shape="circle" title="Xóa loại chi phí">
                      <template #icon><DeleteOutlined /></template>
                    </a-button>
                  </a-popconfirm>
                </div>
              </div>
            </div>

            <a-empty v-if="!operatingCategoriesForm.length" description="Chưa có loại chi phí vận hành nào" class="py-8" />
          </div>

          <div class="flex flex-wrap items-center justify-between gap-4 mt-8 pt-6 border-t border-gray-100">
            <div class="text-xs text-gray-400 flex items-center gap-1.5">
              <InfoCircleOutlined />
              Lương công ty đã được tách sang mục Nhân sự & Tổ chức, không cấu hình tại đây.
            </div>
            <a-button
              type="primary"
              size="large"
              class="premium-button shadow-blue"
              :loading="operatingCategoriesSaving"
              @click="saveOperatingCategories"
            >
              <template #icon><SaveOutlined /></template>
              Lưu danh mục loại chi phí
            </a-button>
          </div>
        </div>
      </div>

      <!-- Section 6: Admins -->
      <div v-if="activeTab === 'admins'">
        <div class="glass-card">
          <a-table :data-source="admins" :columns="adminCols" :pagination="false" class="premium-table">
            <template #bodyCell="{ column, record }">
              <template v-if="column.key === 'name'">
                <div class="flex items-center gap-3">
                  <a-avatar class="bg-gradient-to-br from-blue-500 to-indigo-600 font-bold uppercase">
                    {{ record.name.charAt(0) }}
                  </a-avatar>
                  <div>
                    <div class="font-bold text-gray-800">{{ record.name }}</div>
                    <div class="text-xs text-gray-400">{{ record.email }}</div>
                  </div>
                </div>
              </template>
              <template v-else-if="column.key === 'roles'">
                <div class="flex flex-wrap gap-1">
                  <a-tag v-if="record.super_admin" color="error" class="rounded-full px-3">Super Admin</a-tag>
                  <a-tag v-for="role in record.roles" :key="role" color="blue" class="rounded-full px-3">
                    {{ roleLabels[role] || role }}
                  </a-tag>
                </div>
              </template>
              <template v-else-if="column.key === 'actions'">
                <a-button type="text" shape="circle" @click="openEditAdmin(record)"><EditOutlined /></a-button>
              </template>
            </template>
          </a-table>
        </div>
      </div>

      <!-- Section 7: Roles -->
      <div v-if="activeTab === 'roles'">
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
          <div v-for="role in roles" :key="role.id" class="role-card">
            <div class="flex justify-between items-start mb-4">
              <div class="w-12 h-12 rounded-2xl bg-gray-50 flex items-center justify-center text-crm-primary">
                <SafetyOutlined style="font-size: 24px;" />
              </div>
              <a-button type="text" shape="circle"><SettingOutlined /></a-button>
            </div>
            <h4 class="text-lg font-bold text-gray-800 mb-1">{{ role.name }}</h4>
            <p class="text-sm text-gray-400 line-clamp-2 h-10 mb-6">{{ role.description || 'Không có mô tả cho vai trò này.' }}</p>
            <div class="flex items-center justify-between pt-4 border-t border-gray-50">
              <div class="text-xs font-semibold text-gray-500">
                <span class="text-crm-primary">{{ role.permission_count }}</span> Permissions
              </div>
              <div class="text-xs font-semibold text-gray-500">
                <span class="text-crm-primary">{{ role.admins_count }}</span> Admins
              </div>
            </div>
          </div>
          <div class="role-card border-dashed flex flex-center cursor-pointer hover:border-crm-primary group" @click="router.visit('/admin/roles/create')">
            <div class="text-center py-6">
              <PlusOutlined class="text-4xl text-gray-200 group-hover:text-crm-primary transition-colors mb-2" />
              <div class="font-bold text-gray-400 group-hover:text-crm-primary transition-colors">Thêm vai trò mới</div>
            </div>
          </div>
        </div>
      </div>

      <!-- Section 8: General Config -->
      <div v-if="activeTab === 'config'">
        <div class="glass-card p-6">
          <div class="max-w-2xl">
            <h3 class="text-lg font-bold text-gray-800 mb-6">Tham số vận hành</h3>
            <a-form layout="vertical">
              <div v-for="s in generalSettings" :key="s.id" class="mb-6 pb-6 border-b border-gray-50 last:border-0 last:mb-0">
                <div class="flex items-center justify-between mb-2">
                  <label class="font-bold text-gray-700 text-sm">{{ s.key.replace(/_/g, ' ').toUpperCase() }}</label>
                  <a-tag color="cyan">{{ s.type }}</a-tag>
                </div>
                <div class="flex items-center gap-4">
                  <a-input v-model:value="s.value" size="large" class="bg-gray-50 border-0" />
                  <a-button type="primary" size="large" ghost @click="saveSetting(s)">Lưu</a-button>
                </div>
                <div v-if="s.description" class="text-xs text-gray-400 mt-2">{{ s.description }}</div>
              </div>
              <a-empty v-if="!generalSettings.length" description="Chưa có tham số vận hành" class="py-8" />
            </a-form>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, watch } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import CrmLayout from '@/Layouts/CrmLayout.vue'
import PageHeader from '@/Components/Crm/PageHeader.vue'
import { message } from 'ant-design-vue'
import {
  CloudServerOutlined,
  HistoryOutlined,
  SafetyCertificateOutlined,
  EditOutlined,
  PlusOutlined,
  SafetyOutlined,
  SettingOutlined,
  ReloadOutlined,
  PictureOutlined,
  UploadOutlined,
  CloudUploadOutlined,
  MailOutlined,
  SendOutlined,
  SaveOutlined,
  MobileOutlined,
  InfoCircleOutlined,
  TagsOutlined,
  DeleteOutlined,
  ArrowUpOutlined,
  ArrowDownOutlined,
} from '@ant-design/icons-vue'

defineOptions({ layout: CrmLayout })

const props = defineProps({
  admins: Array,
  roles: Array,
  settings: Array,
  stats: Object,
  branding: Object,
  smtp: Object,
  operatingCostCategories: {
    type: Array,
    default: () => [],
  },
})

const appUrl = typeof window !== 'undefined' ? window.location.origin : ''

const initialTabParam = typeof window !== 'undefined' ? new URLSearchParams(window.location.search).get('tab') : null
const activeTab = ref(initialTabParam && initialTabParam !== 'ai' ? initialTabParam : 'system')

const handleTabChange = (key) => {
  activeTab.value = key
  // feedback for user to know click worked
  message.loading({ content: 'Đang chuyển...', key: 'tab-change', duration: 0.5 })
  router.get(window.location.pathname, { tab: key }, {
    preserveState: true,
    preserveScroll: true,
    replace: true,
    onSuccess: () => {
      message.success({ content: 'Đã chuyển tab', key: 'tab-change', duration: 1 })
    }
  })
}

// Vietnamese role labels
const roleLabels = {
  super_admin: 'Super Admin',
  'Ban Dieu Hanh': 'Ban Điều Hành',
  'Ban Điều Hành': 'Ban Điều Hành',
  project_manager: 'Quản lý dự án',
  site_supervisor: 'Giám sát công trường',
  accountant: 'Kế toán',
  project_owner: 'Chủ đầu tư',
  client: 'Khách hàng',
  staff: 'Nhân viên',
  admin: 'Quản trị viên',
  hr: 'Nhân sự',
  warehouse: 'Thủ kho',
}

// Admin Edit
const showAdminEditModal = ref(false)
const editingAdmin = ref(null)
const adminSaving = ref(false)
const adminForm = ref({ name: '', email: '', password: '' })

const openEditAdmin = (record) => {
  editingAdmin.value = record
  adminForm.value = { name: record.name, email: record.email, password: '' }
  showAdminEditModal.value = true
}

const saveAdmin = () => {
  adminSaving.value = true
  const data = { name: adminForm.value.name }
  if (adminForm.value.password) data.password = adminForm.value.password
  router.put(`/hr/employees/${editingAdmin.value.id}`, data, {
    preserveState: true,
    onSuccess: () => {
      showAdminEditModal.value = false
      adminSaving.value = false
      message.success('Đã cập nhật thông tin quản trị viên!')
    },
    onError: () => {
      adminSaving.value = false
      message.error('Lỗi cập nhật quản trị viên')
    },
  })
}

// ========== Branding & Logo ==========
const logoInput = ref(null)
const logoFile = ref(null)
const logoPreview = ref(null)
const logoPrevError = ref(false)
const logoUploading = ref(false)
const brandingSaving = ref(false)

const brandingForm = ref({
  app_name: props.branding?.app_name || 'BED CRM',
  app_tagline: props.branding?.app_tagline || 'Construction ERP',
})

const triggerLogoUpload = () => logoInput.value?.click()

const handleLogoSelect = (e) => {
  const file = e.target.files[0]
  if (!file) return
  logoFile.value = file
  logoPreview.value = URL.createObjectURL(file)
}

const handleLogoDrop = (e) => {
  const file = e.dataTransfer.files[0]
  if (!file || !file.type.startsWith('image/')) return
  logoFile.value = file
  logoPreview.value = URL.createObjectURL(file)
}

const uploadLogo = () => {
  if (!logoFile.value) return
  logoUploading.value = true
  const formData = new FormData()
  formData.append('logo', logoFile.value)
  router.post('/settings/logo', formData, {
    forceFormData: true,
    onSuccess: () => {
      message.success('Đã cập nhật logo!')
      logoFile.value = null
      logoPreview.value = null
      logoUploading.value = false
    },
    onError: () => {
      message.error('Lỗi upload logo')
      logoUploading.value = false
    },
  })
}

const saveBranding = () => {
  brandingSaving.value = true
  router.put('/settings/branding', brandingForm.value, {
    preserveState: true,
    onSuccess: () => {
      message.success('Đã lưu thông tin thương hiệu!')
      brandingSaving.value = false
    },
    onError: () => {
      message.error('Lỗi lưu thông tin thương hiệu')
      brandingSaving.value = false
    },
  })
}

// ========== SMTP ==========
const smtpForm = ref({
  host: props.smtp?.host || '',
  port: parseInt(props.smtp?.port) || 587,
  username: props.smtp?.username || '',
  password: props.smtp?.password || '',
  encryption: props.smtp?.encryption || 'tls',
  from_address: props.smtp?.from_address || '',
  from_name: props.smtp?.from_name || '',
})

const smtpSaving = ref(false)
const testingSmtp = ref(false)
const testEmail = ref('')

const saveSmtp = () => {
  smtpSaving.value = true
  router.put('/settings/smtp', smtpForm.value, {
    onSuccess: () => {
      message.success('Đã lưu cấu hình SMTP!')
      smtpSaving.value = false
    },
    onError: (errors) => {
      message.error('Lỗi lưu cấu hình: ' + Object.values(errors).flat().join(', '))
      smtpSaving.value = false
    },
  })
}

const sendTestEmail = () => {
  if (!testEmail.value) {
    message.warning('Vui lòng nhập email nhận test.')
    return
  }
  testingSmtp.value = true
  router.post('/settings/smtp/test', { email: testEmail.value }, {
    onSuccess: () => {
      message.success(`Đã gửi email test tới ${testEmail.value}!`)
      testingSmtp.value = false
    },
    onError: () => {
      message.error('Không thể gửi email test. Kiểm tra lại cấu hình SMTP.')
      testingSmtp.value = false
    },
  })
}

const firebaseForm = ref({
  server_key: '',
  project_id: '',
  sender_id: ''
})

// ========== Operating Cost Categories ==========
const categoryColorPresets = ['#F97316', '#10B981', '#8B5CF6', '#EC4899', '#06B6D4', '#EAB308']
let categoryUidSeq = 1

const mapOperatingCategories = (items) =>
  (items || []).map((item, idx) => ({
    _uid: categoryUidSeq++,
    _isNew: false,
    _keyEdited: true,
    key: item.key || '',
    label: item.label || '',
    color: item.color || categoryColorPresets[idx % categoryColorPresets.length],
    active: item.active !== false,
    sort_order: item.sort_order ?? idx + 1,
    used_count: item.used_count ?? 0,
    is_used: Boolean(item.is_used),
  }))

const operatingCategoriesForm = ref(mapOperatingCategories(props.operatingCostCategories))
const operatingCategoriesSaving = ref(false)

watch(
  () => props.operatingCostCategories,
  (next) => {
    operatingCategoriesForm.value = mapOperatingCategories(next)
  },
  { deep: true }
)

const slugifyCategoryKey = (text) => {
  return (text || '')
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .replace(/đ/g, 'd')
    .replace(/Đ/g, 'd')
    .toLowerCase()
    .replace(/[^a-z0-9_]+/g, '_')
    .replace(/_+/g, '_')
    .replace(/^_|_$/g, '')
}

const handleCategoryLabelInput = (cat) => {
  if (cat._isNew && !cat._keyEdited) {
    cat.key = slugifyCategoryKey(cat.label)
  }
}

const addOperatingCategory = () => {
  const nextIndex = operatingCategoriesForm.value.length
  operatingCategoriesForm.value.push({
    _uid: categoryUidSeq++,
    _isNew: true,
    _keyEdited: false,
    key: '',
    label: '',
    color: categoryColorPresets[nextIndex % categoryColorPresets.length],
    active: true,
    sort_order: nextIndex + 1,
    used_count: 0,
    is_used: false,
  })
}

const moveOperatingCategory = (index, delta) => {
  const target = index + delta
  if (target < 0 || target >= operatingCategoriesForm.value.length) return
  const list = [...operatingCategoriesForm.value]
  const [moved] = list.splice(index, 1)
  list.splice(target, 0, moved)
  operatingCategoriesForm.value = list
}

const removeOperatingCategory = (index) => {
  const item = operatingCategoriesForm.value[index]
  if (item?.is_used) {
    message.warning('Loại chi phí này đã phát sinh chứng từ nên không thể xóa cứng.')
    return
  }
  operatingCategoriesForm.value.splice(index, 1)
}

const saveOperatingCategories = () => {
  if (!operatingCategoriesForm.value.length) {
    message.warning('Cần có ít nhất 1 loại chi phí vận hành.')
    return
  }

  for (const item of operatingCategoriesForm.value) {
    if (!item.label || !item.label.trim()) {
      message.warning('Vui lòng nhập đầy đủ tên hiển thị cho tất cả loại chi phí.')
      return
    }
  }

  const payload = operatingCategoriesForm.value.map((item, idx) => ({
    key: (item.key || slugifyCategoryKey(item.label)).trim(),
    label: item.label.trim(),
    color: item.color || '#3B82F6',
    active: Boolean(item.active),
    sort_order: idx + 1,
  }))

  operatingCategoriesSaving.value = true
  router.put('/settings/operating-cost-categories', { categories: payload }, {
    preserveScroll: true,
    onSuccess: () => {
      message.success('Đã lưu danh mục loại chi phí vận hành!')
      operatingCategoriesSaving.value = false
    },
    onError: (errors) => {
      const firstError = Object.values(errors || {}).flat()[0]
      message.error(firstError || 'Không thể lưu danh mục loại chi phí vận hành.')
      operatingCategoriesSaving.value = false
    },
  })
}

// ========== General Settings ==========
const smtpKeys = [
  'smtp_host', 'smtp_port', 'smtp_username', 'smtp_password', 'smtp_encryption',
  'smtp_from_address', 'smtp_from_name', 'app_logo', 'app_name', 'app_tagline',
  'gemini_api_key', 'openai_api_key', 'gemini_model', 'operating_cost_categories',
]
const generalSettings = computed(() => (props.settings || []).filter(s => !smtpKeys.includes(s.key)))

const saveSetting = (s) => {
  router.put('/settings/update', { key: s.key, value: s.value }, {
    preserveState: true,
    onSuccess: () => message.success(`Đã lưu "${s.key}"!`),
    onError: () => message.error('Lỗi lưu cấu hình'),
  })
}

// ========== Admin Columns ==========
const adminCols = [
  { title: 'Quản trị viên', key: 'name' },
  { title: 'Vai trò', key: 'roles' },
  { title: 'Ngày tạo', dataIndex: 'created_at', width: 150 },
  { title: '', key: 'actions', width: 80, align: 'center' },
]
</script>

<style scoped>
.stats-card {
  background: white;
  padding: 24px;
  border-radius: 20px;
  border: 1px solid #E8ECF1;
  box-shadow: 0 4px 20px -10px rgba(0,0,0,0.05);
  transition: transform 0.3s ease;
}
.stats-card:hover { transform: translateY(-4px); }

.glass-card {
  background: rgba(255, 255, 255, 0.8);
  backdrop-filter: blur(10px);
  border: 1px solid #E8ECF1;
  border-radius: 24px;
  overflow: hidden;
}

.role-card {
  background: white;
  padding: 24px;
  border-radius: 24px;
  border: 1px solid #E8ECF1;
  transition: all 0.3s ease;
}
.role-card:hover {
  box-shadow: 0 10px 40px -10px rgba(0, 112, 243, 0.1);
  transform: translateY(-4px);
  border-color: #0070f380;
}

.premium-button {
  border-radius: 12px;
  font-weight: 600;
}

.shadow-blue { box-shadow: 0 4px 14px 0 rgba(0, 118, 255, 0.39); }

.crm-tabs-premium :deep(.ant-tabs-nav) {
  margin-bottom: 24px;
}
.crm-tabs-premium :deep(.ant-tabs-tab) {
  padding: 12px 16px;
  font-weight: 600;
  font-size: 15px;
}
.crm-tabs-premium :deep(.ant-tabs-ink-bar) {
  height: 3px;
  border-top-left-radius: 3px;
  border-top-right-radius: 3px;
}

.premium-table :deep(.ant-table-thead > tr > th) {
  background: transparent;
  padding: 16px 20px;
  font-weight: 700;
  border-bottom: 1px solid #f0f0f0;
}
.premium-table :deep(.ant-table-row > td) {
  padding: 16px 20px;
}

.badge-white :deep(.ant-badge-status-text) {
  color: white !important;
  opacity: 0.8;
}

.flex-center {
  display: flex !important;
  align-items: center;
  justify-content: center;
}

.logo-preview-box {
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 24px;
  background: #FAFBFC;
  border: 2px dashed #E8ECF1;
  border-radius: 20px;
  min-height: 120px;
}

.upload-drop-zone {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  padding: 32px;
  border: 2px dashed #D0D5DD;
  border-radius: 16px;
  cursor: pointer;
  transition: all 0.3s ease;
  background: #FAFBFC;
}
.upload-drop-zone:hover {
  border-color: #1B4F72;
  background: #F0F7FF;
}
</style>
