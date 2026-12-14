// Zoom rules for the WatchTower Live Access street map.

/** No street tiles are requested below this: the overview is the province map alone. */
export const TILE_MIN_ZOOM = 9

/** Off-campus locations are only known to about a city, so they are drawn as an area this wide. */
export const AREA_RADIUS_M = 10000

export const PLACE_ZOOM = { campus: 17, elsewhere: 12 }

export const zoomForPlace = (place) => (place.campus ? PLACE_ZOOM.campus : PLACE_ZOOM.elsewhere)

/** Where a place is drawn: the campus has a precise point of its own. */
export const pointFor = (place, campus) => (place.campus && campus ? [campus.lat, campus.lon] : [place.lat, place.lon])

/** 1 = solid province map, 0 = outlines only, over the zoom steps where streets fade in. */
export const provinceFill = (zoom) => Math.min(1, Math.max(0, (10.5 - zoom) / 2))
