// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.
//
// Icon registry for buildiq (ADR-077 semantic icon vocabulary).
//
// CnAppNav, CnIcon, CnIndexPage / CnDetailPage headers and empty states resolve
// an `icon` by PascalCase name through the registry that `registerIcons()`
// populates. A name that is not registered renders NO icon in the navigation —
// not a fallback glyph — so this file must cover every `icon` the manifests and
// register files name. Keep it in sync when you add a menu entry.
//
// Generated from the app's own manifests; every name is verified to exist in
// vue-material-design-icons.

import AccountMultipleOutline from 'vue-material-design-icons/AccountMultipleOutline.vue'
import Api from 'vue-material-design-icons/Api.vue'
import AppsBox from 'vue-material-design-icons/AppsBox.vue'
import ArrowUpBoldCircleOutline from 'vue-material-design-icons/ArrowUpBoldCircleOutline.vue'
import BookOpenVariantOutline from 'vue-material-design-icons/BookOpenVariantOutline.vue'
import ChartBoxOutline from 'vue-material-design-icons/ChartBoxOutline.vue'
import CheckCircle from 'vue-material-design-icons/CheckCircle.vue'
import ClipboardCheckOutline from 'vue-material-design-icons/ClipboardCheckOutline.vue'
import ClipboardText from 'vue-material-design-icons/ClipboardText.vue'
import CogOutline from 'vue-material-design-icons/CogOutline.vue'
import ContentCopy from 'vue-material-design-icons/ContentCopy.vue'
import ContentSaveEditOutline from 'vue-material-design-icons/ContentSaveEditOutline.vue'
import ContentSaveOutline from 'vue-material-design-icons/ContentSaveOutline.vue'
import DatabaseExportOutline from 'vue-material-design-icons/DatabaseExportOutline.vue'
import DatabaseOutline from 'vue-material-design-icons/DatabaseOutline.vue'
import DatabasePlusOutline from 'vue-material-design-icons/DatabasePlusOutline.vue'
import DatabaseRemoveOutline from 'vue-material-design-icons/DatabaseRemoveOutline.vue'
import DeleteOutline from 'vue-material-design-icons/DeleteOutline.vue'
import FileDocumentMultipleOutline from 'vue-material-design-icons/FileDocumentMultipleOutline.vue'
import FileDocumentOutline from 'vue-material-design-icons/FileDocumentOutline.vue'
import Flash from 'vue-material-design-icons/Flash.vue'
import FormSelect from 'vue-material-design-icons/FormSelect.vue'
import Github from 'vue-material-design-icons/Github.vue'
import HeartOutline from 'vue-material-design-icons/HeartOutline.vue'
import HelpCircleOutline from 'vue-material-design-icons/HelpCircleOutline.vue'
import History from 'vue-material-design-icons/History.vue'
import ImageOutline from 'vue-material-design-icons/ImageOutline.vue'
import MapMarkerPath from 'vue-material-design-icons/MapMarkerPath.vue'
import MessageTextOutline from 'vue-material-design-icons/MessageTextOutline.vue'
import OpenInNew from 'vue-material-design-icons/OpenInNew.vue'
import PackageVariant from 'vue-material-design-icons/PackageVariant.vue'
import PencilOutline from 'vue-material-design-icons/PencilOutline.vue'
import PencilRulerOutline from 'vue-material-design-icons/PencilRulerOutline.vue'
import PowerPlugOutline from 'vue-material-design-icons/PowerPlugOutline.vue'
import PuzzleOutline from 'vue-material-design-icons/PuzzleOutline.vue'
import Robot from 'vue-material-design-icons/Robot.vue'
import RobotOutline from 'vue-material-design-icons/RobotOutline.vue'
import RouterNetwork from 'vue-material-design-icons/RouterNetwork.vue'
import Sitemap from 'vue-material-design-icons/Sitemap.vue'
import SourceBranch from 'vue-material-design-icons/SourceBranch.vue'
import StoreOutline from 'vue-material-design-icons/StoreOutline.vue'
import Table from 'vue-material-design-icons/Table.vue'
import TestTube from 'vue-material-design-icons/TestTube.vue'
import TrayArrowDown from 'vue-material-design-icons/TrayArrowDown.vue'
import VectorPolylinePlus from 'vue-material-design-icons/VectorPolylinePlus.vue'
import ViewDashboardOutline from 'vue-material-design-icons/ViewDashboardOutline.vue'
import ViewGridOutline from 'vue-material-design-icons/ViewGridOutline.vue'

export default {
	// ApplicationDetailActions declares its whole action cluster as
	// CnActionButtons descriptors, which name icons as STRINGS resolved by
	// CnIcon — so every icon it names has to be registered here or it renders
	// the help-circle fallback.
	AccountMultipleOutline,
	CogOutline,
	ContentCopy,
	ContentSaveOutline,
	DatabasePlusOutline,
	DatabaseRemoveOutline,
	DeleteOutline,
	Github,
	HeartOutline,
	HelpCircleOutline,
	OpenInNew,
	PencilRulerOutline,
	TrayArrowDown,
	ArrowUpBoldCircleOutline,
	Api,
	AppsBox,
	BookOpenVariantOutline,
	ChartBoxOutline,
	CheckCircle,
	ClipboardCheckOutline,
	ClipboardText,
	ContentSaveEditOutline,
	DatabaseExportOutline,
	DatabaseOutline,
	FileDocumentMultipleOutline,
	FileDocumentOutline,
	Flash,
	FormSelect,
	History,
	ImageOutline,
	MapMarkerPath,
	MessageTextOutline,
	PackageVariant,
	PencilOutline,
	PowerPlugOutline,
	PuzzleOutline,
	Robot,
	RobotOutline,
	RouterNetwork,
	Sitemap,
	SourceBranch,
	StoreOutline,
	Table,
	TestTube,
	VectorPolylinePlus,
	ViewDashboardOutline,
	ViewGridOutline,
}
