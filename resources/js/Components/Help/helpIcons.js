// Icons a Help Center article can name via its `icon` field (resources/help/*.php).
// Explicit imports keep the bundle small — add a name here before using it in content.
import {
  AcademicCapIcon, ArchiveBoxIcon, ArrowRightOnRectangleIcon, BanknotesIcon, BeakerIcon, BellIcon,
  BookOpenIcon, BriefcaseIcon, BuildingLibraryIcon, BuildingOffice2Icon, CalendarDaysIcon, CameraIcon,
  ChartBarIcon, ChatBubbleLeftRightIcon, ClipboardDocumentCheckIcon, ClipboardDocumentListIcon,
  ClockIcon, Cog6ToothIcon, ComputerDesktopIcon, CpuChipIcon, DocumentCheckIcon, DocumentTextIcon,
  ExclamationTriangleIcon, FingerPrintIcon, FolderOpenIcon, GlobeAltIcon, HeartIcon, HomeIcon, HomeModernIcon,
  IdentificationIcon, InboxIcon, KeyIcon, LifebuoyIcon, MagnifyingGlassIcon, MapPinIcon,
  MegaphoneIcon, NewspaperIcon, PencilSquareIcon, PresentationChartLineIcon, PrinterIcon, QrCodeIcon,
  ScaleIcon, ServerStackIcon, ShieldCheckIcon, ShieldExclamationIcon, ShoppingCartIcon, SignalIcon, SparklesIcon, StarIcon,
  TableCellsIcon, TicketIcon, TrophyIcon, TruckIcon, UserGroupIcon, UserIcon, UsersIcon, VideoCameraIcon,
  WrenchScrewdriverIcon,
} from '@heroicons/vue/24/outline'

const icons = {
  AcademicCapIcon, ArchiveBoxIcon, ArrowRightOnRectangleIcon, BanknotesIcon, BeakerIcon, BellIcon,
  BookOpenIcon, BriefcaseIcon, BuildingLibraryIcon, BuildingOffice2Icon, CalendarDaysIcon, CameraIcon,
  ChartBarIcon, ChatBubbleLeftRightIcon, ClipboardDocumentCheckIcon, ClipboardDocumentListIcon,
  ClockIcon, Cog6ToothIcon, ComputerDesktopIcon, CpuChipIcon, DocumentCheckIcon, DocumentTextIcon,
  ExclamationTriangleIcon, FingerPrintIcon, FolderOpenIcon, GlobeAltIcon, HeartIcon, HomeIcon, HomeModernIcon,
  IdentificationIcon, InboxIcon, KeyIcon, LifebuoyIcon, MagnifyingGlassIcon, MapPinIcon,
  MegaphoneIcon, NewspaperIcon, PencilSquareIcon, PresentationChartLineIcon, PrinterIcon, QrCodeIcon,
  ScaleIcon, ServerStackIcon, ShieldCheckIcon, ShieldExclamationIcon, ShoppingCartIcon, SignalIcon, SparklesIcon, StarIcon,
  TableCellsIcon, TicketIcon, TrophyIcon, TruckIcon, UserGroupIcon, UserIcon, UsersIcon, VideoCameraIcon,
  WrenchScrewdriverIcon,
}

export function helpIcon(name) {
  return icons[name] ?? DocumentTextIcon
}
