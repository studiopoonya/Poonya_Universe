export interface Studio {
  id: number
  name: string
  slug: string
  /** studio = self photo studio booked by length; photobox = arrival hour + N sessions, hour shared up to the quota */
  type: 'studio' | 'photobox'
  /** Photobox: sessions sold per arrival hour */
  session_quota?: number | null
  /** Photobox: sessions per hour on Sat/Sun (null = same as weekdays) */
  weekend_session_quota?: number | null
  description: string
  price: number
  weekend_price?: number | null
  capacity: number
  features: string[]
  thumbnail_url?: string
  /** Every photo in order, cover first (the booking page slides through them) */
  photos?: string[]
  /** More people than `capacity` that "extra person" add-ons allow (0 = fixed) — only on studio lists */
  extra_people?: number
  color: string
  is_active: boolean
  sort_order: number
}

export interface Slot {
  id: number
  start_time: string
  end_time: string
  is_available: boolean
  /** Photobox only: sessions still free in this hour */
  remaining?: number
}

export interface BookingPayload {
  studio_id: number
  slot_id: number
  date: string
  customer_name: string
  customer_email: string
  customer_phone: string
  notes?: string
  sessions?: number
  /** addon id → quantity */
  addons?: Record<number, number>
}

export interface Addon {
  id: number
  name: string
  description?: string | null
  price: number
  max_qty: number
  /** Only offered for this kind of studio (null = every studio) */
  studio_type?: Studio['type'] | null
  /** Each one bought lets one more person in */
  adds_people?: boolean
  is_active?: boolean
  sort_order?: number
}

/** What the booking form offers besides the studio (GET /booking-extras) */
export interface BookingExtras {
  addons: Addon[]
  cancellation_policy: string
  referral: { friend_percent: number } | null
}

export interface BookingResponse {
  booking_id: number
  order_id: string
  expires_at?: string
  /** Midtrans QRIS payload — drawn as a QR on our page. Absent when nothing is left to pay (100% promo) */
  qr_string?: string
  /** Midtrans fallback when QRIS isn't available: Snap popup token */
  payment_token?: string
  /** Xendit: hosted checkout page to send the customer to */
  payment_url?: string
  provider?: 'midtrans' | 'xendit'
  status?: 'confirmed' | 'onsite'
}

export interface Quote {
  per_session: number
  sessions: number
  base_price: number
  is_weekend: boolean
  discount: number
  addons: { addon_id: number; name: string; price: number; qty: number; total: number }[]
  addons_total: number
  addons_error: string | null
  total: number
  promo: { code: string; label: string } | null
  promo_error: string | null
}

export interface Booking {
  id: number
  order_id: string
  status: 'pending' | 'onsite' | 'confirmed' | 'cancelled' | 'expired'
  customer_name: string
  customer_email: string
  customer_phone: string
  notes?: string
  expires_at: string
  confirmed_at?: string
  /** Set once the customer checked in at the studio: the booking is used */
  checked_in_at?: string | null
  checked_in_by?: string | null
  studio: Studio
  slot: { date: string; start_time: string; end_time: string }
  /** End of the last session (HH:MM) */
  end_time?: string | null
  sessions?: number
  payment?: { amount: number; status: string; method?: string; gateway?: string; cash_received?: number | null; cash_change?: number | null; refund_amount?: number | null }
  addons?: { name: string; qty: number; price: number }[]
}

export interface DashboardStats {
  total_revenue: number
  total_bookings: number
  confirmed_bookings: number
  upcoming_today: number
}
