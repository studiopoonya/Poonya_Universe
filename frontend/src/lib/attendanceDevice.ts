const KEY = 'attendance-device'

/** Token that lets this browser open the clock-in page; made by an admin in Absen → Tablet. */
export interface AttendanceDevice { id: number; token: string }

export function getAttendanceDevice(): AttendanceDevice | null {
  try { return JSON.parse(localStorage.getItem(KEY) || 'null') } catch { return null }
}

export function saveAttendanceDevice(device: AttendanceDevice | null) {
  if (device) localStorage.setItem(KEY, JSON.stringify(device))
  else localStorage.removeItem(KEY)
}
