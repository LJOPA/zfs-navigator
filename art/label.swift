// A button's name as raw RGBA pixels on stdout, at the bottom right of a w by h picture:
// bold italic sans-serif with a black outline all round and a drop shadow. SCALE draws it
// that many times larger (2 for the double-size copy that sharp screens get).
//   swift art/label.swift WIDTH HEIGHT RRGGBB "first line|second line" [SCALE [RIGHT MARGIN [plain]]]
// plain leaves out the outline and shadow.
import AppKit

let args = CommandLine.arguments
let w = Int(args[1])!, h = Int(args[2])!, hex = Int(args[3], radix: 16)!
let s = CGFloat(args.count > 5 ? Int(args[5])! : 1)
let plain = args.count > 7
let margin = CGFloat(args.count > 6 ? Int(args[6])! : 7)
var pixels = [UInt8](repeating: 0, count: w * h * 4)
let context = CGContext(data: &pixels, width: w, height: h, bitsPerComponent: 8, bytesPerRow: w * 4,
                        space: CGColorSpace(name: CGColorSpace.sRGB)!,
                        bitmapInfo: CGImageAlphaInfo.premultipliedLast.rawValue)!
NSGraphicsContext.current = NSGraphicsContext(cgContext: context, flipped: false)
let font = NSFont(name: "Arial-BoldItalicMT", size: 14 * s)!
let colour = NSColor(srgbRed: CGFloat(hex >> 16 & 255) / 255, green: CGFloat(hex >> 8 & 255) / 255,
                     blue: CGFloat(hex & 255) / 255, alpha: 1)
// Lines from the bottom up; each drawn as a black outline-and-shadow first, then the letters.
for (i, line) in args[4].split(separator: "|").reversed().enumerated() {
    let text = String(line) as NSString
    let width = text.size(withAttributes: [.font: font]).width
    let at = NSPoint(x: (CGFloat(w) - width - margin * s).rounded(), y: s * CGFloat(5 + 15 * i))
    if !plain { for (dx, dy) in [(-1.0, 0.0), (1.0, 0.0), (0.0, 1.0), (0.0, -1.0),
                     (-1.0, 1.0), (1.0, 1.0), (-1.0, -1.0), (1.0, -1.0), (2.0, -2.0)] {
        text.draw(at: NSPoint(x: at.x + s * dx, y: at.y + s * dy),
                  withAttributes: [.font: font, .foregroundColor: NSColor.black])
    } }
    text.draw(at: at, withAttributes: [.font: font, .foregroundColor: colour])
}
FileHandle.standardOutput.write(Data(pixels))
